<?php

namespace App\Services;

use App\Domain\Org\DepartmentRules;
use App\Domain\Sync\ExportFileNames;
use App\Enums\BookingTypeEnum;
use App\Enums\DepartmentEnum;
use App\Enums\DigitalHatchFileEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\User;
use App\Support\JsonTimestamp;
use App\Support\PhoneNumber;
use App\Traits\GuardsDigitalHatchRuns;
use App\Traits\HatchExportable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class UsersExportService
{
    use GuardsDigitalHatchRuns, HatchExportable;

    private const NO_BOOKING_TYPE_ID = 9999;

    public const DELETED_SIGN_ID = 9999;

    public function __construct(private readonly StorageService $storageService)
    {
    }

    public function export(bool $force = false): array
    {
        return $this->locked('send-users', function () use ($force): array {
            $waiting = [];
            $errors = [];

            try {
                $built = $this->run($waiting, forFtp: true);
            } catch (\Throwable $e) {
                Log::error('UsersExportService: could not build users file: ' . $e->getMessage());

                return ['destination' => $this->exportDestination(), 'built' => ['written' => false, 'reason' => 'error'], 'file' => null, 'marked' => 0, 'errors' => [$e->getMessage()]];
            }

            $sentFile = null;

            if (($built['written'] ?? false) || ($built['reason'] ?? '') === 'unchanged') {
                try {
                    $this->send($built['bucket_key'], $force);
                    $sentFile = $built['file'];
                } catch (\Throwable $e) {
                    Log::error('UsersExportService: could not send users file: ' . $e->getMessage());
                    $errors[] = $e->getMessage();
                }
            }

            $marked = $errors === [] ? $this->markSent($waiting) : 0;

            return ['destination' => $this->exportDestination(), 'built' => $built, 'file' => $sentFile, 'marked' => $marked, 'errors' => $errors];
        });
    }

    public function exportToBucket(): array
    {
        if (!config('app.export_json.enabled', true)) {
            return ['skipped' => 'export_json_disabled'];
        }

        $lock = Cache::lock('digital-hatch:send-users', 600);

        if (!$lock->get()) {
            Log::info('Digital hatch users export to the bucket skipped: another run is working.');

            return ['skipped' => 'busy'];
        }

        try {
            $waiting = [];

            try {
                $built = $this->run($waiting);
            } catch (\Throwable $e) {
                Log::error('UsersExportService: could not build users file for bucket: ' . $e->getMessage());

                return ['built' => ['written' => false, 'reason' => 'error'], 'errors' => [$e->getMessage()]];
            }

            $this->rememberInApp($waiting);

            return ['built' => $built, 'errors' => []];
        } finally {
            $lock->release();
        }
    }

    public function run(array &$waiting = [], bool $forFtp = false): array
    {
        $this->settleInactiveNeverSent();
        $rows = $this->payload($waiting);

        if ($rows === []) {
            return ['written' => false, 'reason' => 'nothing_waiting'];
        }

        $fileName = ExportFileNames::usersFile(now(config('app.export_json.timezone')), DigitalHatchFileEnum::USERS->fileNamePrefix());
        $directory = $forFtp ? DigitalHatchFileEnum::USERS->ftpBucketDirectory() : DigitalHatchFileEnum::USERS->bucketDirectory();

        usort($rows, fn (array $first, array $second): int => strcmp((string) $first['personal_id'], (string) $second['personal_id']));

        $json = json_encode(['users' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $result = ['file' => $fileName, 'users' => count($rows), 'in_file' => count($rows)];

        $bucketKey = $this->storageService->putJsonToBucket($fileName, $directory, $json);
        $this->noteBucketWrite($fileName, $json);

        return ['written' => true, 'bucket_key' => $bucketKey, ...$result];
    }

    private function markSent(array $waiting): int
    {
        $this->rememberInApp($waiting);

        return User::markRolesExported($waiting);
    }

    private function rememberInApp(array $waiting): void
    {
        foreach (array_chunk(array_keys($waiting), 2000) as $ids) {
            User::query()->whereIn('id', $ids)->toBase()->update(['in_app' => true]);
        }
    }

    public function payload(array &$waiting = []): array
    {
        $superAdmin = RoleEnum::SUPER_ADMIN->toSpatieRoleName();
        $bookingTypeIds = BookingTypeEnum::mobileSyncedIds();

        $sendsDeleted = (bool) config('app.export_json.users_deleted_sign', false);

        $users = User::query()
            ->where('is_exported_role', false)
            ->where(fn ($query) => $query
                ->where(fn ($active) => $active
                    ->where('is_deleted', false)
                    ->where(fn ($reach) => $reach->has('permissions')->orWhereHas('roles', fn ($roles) => $roles->where('name', $superAdmin))->orWhere('in_app', true)))
                ->when($sendsDeleted, fn ($either) => $either->orWhere(fn ($gone) => $gone->where('is_deleted', true)->where('in_app', true))))
            ->with(['permissions:id,name', 'roles:id,name', 'unit', 'department'])
            ->get();

        $rows = [];
        $waiting = [];
        $unknownDepartments = [];
        $leftOutWithoutRole = 0;

        foreach ($users as $user) {
            if ($user->is_deleted) {
                if (($row = $this->deletedRow($user)) !== null) {
                    $rows[] = $row;
                    $waiting[$user->id] = $user->getRawOriginal('updated_at');
                }

                continue;
            }

            $idsByRole = [];

            foreach ($user->permissions as $permission) {
                $parsed = PermissionEnum::parsePermissionName($permission->name);

                if ($parsed === null) {
                    continue;
                }

                $role = $parsed['permission']->toRoleEnum();

                if ($role->isWebOnly() || !in_array($parsed['booking_type_id'], $bookingTypeIds, true)) {
                    continue;
                }

                $idsByRole[$role->value][] = $parsed['booking_type_id'];
            }

            if ($user->roles->contains('name', $superAdmin)) {
                $idsByRole[RoleEnum::SUPER_ADMIN->value] = $bookingTypeIds;
            }

            ksort($idsByRole);

            $bookingTypeRoles = [];

            foreach ($idsByRole as $roleId => $ids) {
                $ids = array_values(array_unique($ids));
                sort($ids);

                $bookingTypeRoles[] = ['role_id' => $roleId, 'booking_type_ids' => $ids];
            }

            $withoutRole = $bookingTypeRoles === [];

            if ($withoutRole && !$user->in_app) {
                continue;
            }

            if ($withoutRole) {
                $bookingTypeRoles = [['role_id' => RoleEnum::USER->value, 'booking_type_ids' => [self::NO_BOOKING_TYPE_ID]]];
            }

            $personalId = UserService::normalizePersonalId($user->personal_id);
            $phone = PhoneNumber::clean($user->phone);
            $createdAt = $user->created_at ? JsonTimestamp::format($user->created_at) : null;
            $updatedAt = $user->updated_at ? JsonTimestamp::format($user->updated_at) : null;

            $missing = [];

            if ($personalId === null) {
                $missing[] = 'personal_id';
            }

            if ($phone === null || preg_match('/^05\d{8}$/', $phone) !== 1) {
                $missing[] = 'phone';
            }

            $unitId = $user->unit?->applicationId();

            if ($unitId === null) {
                $missing[] = 'unit_id';
            }

            if ($createdAt === null) {
                $missing[] = 'created_at';
            }

            if ($updatedAt === null) {
                $missing[] = 'updated_at';
            }

            if ($missing !== []) {
                if ($withoutRole) {
                    $leftOutWithoutRole++;
                } else {
                    Log::warning("UsersExportService: personalNumber {$user->personal_number} has not been exported since he has no " . implode(', ', $missing) . '.');
                }

                continue;
            }

            $departmentId = DepartmentRules::isSharedWithMobile($user->department) ? $user->department->applicationId() : null;

            if ($departmentId === null && $user->department_id !== null) {
                $unknownDepartments[(int) $user->department_id] = ($unknownDepartments[(int) $user->department_id] ?? 0) + 1;
            }

            $rows[] = [
                'personal_id' => $personalId,
                'phone' => $phone,
                'unit_id' => $unitId,
                'booking_type_roles' => $bookingTypeRoles,
                'department_id' => $departmentId,
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
            ];
            $waiting[$user->id] = $user->getRawOriginal('updated_at');
        }

        if ($leftOutWithoutRole > 0) {
            Log::info("UsersExportService: {$leftOutWithoutRole} people without a role for the application are not in the file, having no personal_id, phone or unit_id to go out with.");
        }

        if ($unknownDepartments !== []) {
            Log::warning('UsersExportService: ' . array_sum($unknownDepartments) . ' people go out without their department - the mobile app does not know department id(s) '
                . implode(', ', array_keys($unknownDepartments)) . '; only the shared departments (' . implode(', ', array_map(fn (DepartmentEnum $department): int => $department->value, DepartmentEnum::cases())) . ') travel.');
        }

        usort($rows, fn (array $first, array $second): int => strcmp($first['personal_id'], $second['personal_id']));

        return $rows;
    }

    public function settleInactiveNeverSent(): int
    {
        return User::query()
            ->where('is_deleted', true)
            ->where('in_app', false)
            ->where('is_exported_role', false)
            ->toBase()
            ->update(['is_exported_role' => true]);
    }

    private function deletedRow(User $user): ?array
    {
        $personalId = UserService::normalizePersonalId($user->personal_id);
        $phone = PhoneNumber::clean($user->phone);
        $createdAt = $user->created_at ? JsonTimestamp::format($user->created_at) : null;
        $updatedAt = $user->updated_at ? JsonTimestamp::format($user->updated_at) : null;

        if ($personalId === null || $phone === null || preg_match('/^05\d{8}$/', $phone) !== 1 || $createdAt === null || $updatedAt === null) {
            Log::warning("UsersExportService: personalNumber {$user->personal_number} is inactive but cannot leave the application - no valid personal_id, phone or dates.");

            return null;
        }

        return [
            'personal_id' => $personalId,
            'phone' => $phone,
            'unit_id' => self::DELETED_SIGN_ID,
            'booking_type_roles' => [['role_id' => self::DELETED_SIGN_ID, 'booking_type_ids' => [self::NO_BOOKING_TYPE_ID]]],
            'department_id' => null,
            'created_at' => $createdAt,
            'updated_at' => $updatedAt,
        ];
    }
}
