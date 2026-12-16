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

/**
 * The users file (r2b): the people whose users.is_exported_role is false, each with everything they have now.
 *
 *   export()          to the FTP (exportUsersJson:ftp), and then their flag turns true
 *   exportToBucket()  to the bucket (exportUsersJson:bucket); the flag stays false, so the FTP export still finds them
 *
 * A change to a field of the file or to their roles turns the flag back to false (MarksExportedRows).
 */
class UsersExportService
{
    use GuardsDigitalHatchRuns, HatchExportable;

    /**
     * Stands for "no booking type": the application takes every role from a person who comes as USER on it alone.
     * Agreed with the mobile side (UserJsonService there), so no real booking type may ever get this id.
     */
    private const NO_BOOKING_TYPE_ID = 9999;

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

    /** Writes the day's file: for the bucket the people waiting now, for the FTP those beside the ones it already sent today. */
    public function run(array &$waiting = [], bool $forFtp = false): array
    {
        $rows = $this->payload($waiting);

        if ($rows === []) {
            return ['written' => false, 'reason' => 'nothing_waiting'];
        }

        $fileName = ExportFileNames::usersFile(now(config('app.export_json.timezone')), DigitalHatchFileEnum::USERS->fileNamePrefix());
        $directory = $forFtp ? DigitalHatchFileEnum::USERS->ftpBucketDirectory() : DigitalHatchFileEnum::USERS->bucketDirectory();
        $existing = $forFtp ? $this->sentToday($fileName, $directory) : null;

        $inFile = [];
        foreach ((json_decode((string) $existing, true)['users'] ?? []) as $row) {
            if (is_array($row) && isset($row['personal_id'])) {
                $inFile[(string) $row['personal_id']] = $row;
            }
        }

        // A person whose roles changed again replaces their row.
        foreach ($rows as $row) {
            $inFile[$row['personal_id']] = $row;
        }

        $users = array_values($inFile);
        usort($users, fn (array $first, array $second): int => strcmp((string) $first['personal_id'], (string) $second['personal_id']));

        $json = json_encode(['users' => $users], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $result = ['file' => $fileName, 'users' => count($rows), 'in_file' => count($users)];

        if ($existing === $json) {
            return ['written' => false, ...$result, 'reason' => 'unchanged', 'bucket_key' => $this->storageService->buildBucketKey($directory, $fileName)];
        }

        $bucketKey = $this->storageService->putJsonToBucket($fileName, $directory, $json);
        $this->noteBucketWrite($fileName, $json);

        return ['written' => true, 'bucket_key' => $bucketKey, ...$result];
    }

    /** @param array<int, string|null> $waiting the people of the file, from payload() */
    private function markSent(array $waiting): int
    {
        $this->rememberInApp($waiting);

        return User::markRolesExported($waiting);
    }

    /**
     * The application knows the people of the file from now on (users.in_app), so whoever loses everything still goes out once
     * more, as USER on no booking type, which clears them there. Whatever changed since the file was read, and after a
     * bucket export too: the application may have read that file.
     */
    private function rememberInApp(array $waiting): void
    {
        foreach (array_chunk(array_keys($waiting), 2000) as $ids) {
            User::query()->whereIn('id', $ids)->toBase()->update(['in_app' => true]);
        }
    }

    /**
     * One row per person whose access changed (is_exported_role = 0), carrying everything they have now on the booking
     * types of the mobile app - the app cleans the person's roles and permissions and gives them again from this row.
     * A person missing personal_id, phone (05XXXXXXXX), unit_id, created_at or updated_at is left out and logged (those
     * without a role as one number); they stay waiting and go out on the first run after the field is filled.
     * department_id may be null.
     *
     * The keys of a row never change. Since 2026-12-10 the VALUE of unit_id is the application id of the person's unit
     * (units.application_id) and the value of department_id is the application id of their department
     * (departments.application_id) - the numbers the org file carries as unit_id / department_id and the application
     * keeps as web_id. Both default to the row's own id, so until the super admin sets another number the file holds
     * exactly what it always held.
     */
    public function payload(array &$waiting = []): array
    {
        $superAdmin = RoleEnum::SUPER_ADMIN->toSpatieRoleName();
        // Only the booking types of the mobile app (מפקדת מחנה) - ICT and ביטחון מידע permissions never go out.
        $bookingTypeIds = BookingTypeEnum::mobileSyncedIds();

        $users = User::query()
            ->where('is_deleted', false)
            ->where('is_exported_role', false)
            // ...and the people the application holds (in_app) even with nothing left: their row is what clears them there
            ->where(fn ($query) => $query->has('permissions')->orWhereHas('roles', fn ($roles) => $roles->where('name', $superAdmin))->orWhere('in_app', true))
            ->with(['permissions:id,name', 'roles:id,name', 'unit', 'department'])
            ->get();

        $rows = [];
        $waiting = [];
        $unknownDepartments = [];
        $leftOutWithoutRole = 0;

        foreach ($users as $user) {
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

            // Nothing on the booking types of the mobile app (only ICT / ביטחון מידע roles, or nothing at all): a person the
            // application never held gets no row; one it holds goes out as USER on "no booking type", which clears them there.
            $withoutRole = $bookingTypeRoles === [];

            if ($withoutRole && !$user->in_app) {
                continue;
            }

            // Never an empty list: the hatch's schema refuses it, and with it the whole file.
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

            // What the application knows the person's unit by. Null without a unit (or with one that is not there).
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

            // Not marked as sent: they stay waiting and go out on the first run after the field is filled.
            if ($missing !== []) {
                // Without a role they are mostly people an import made of an ID number alone: a line each, on every run, would bury the rest.
                if ($withoutRole) {
                    $leftOutWithoutRole++;
                } else {
                    Log::warning("UsersExportService: personalNumber {$user->personal_number} has not been exported since he has no " . implode(', ', $missing) . '.');
                }

                continue;
            }

            // Only the shared departments (DepartmentEnum) travel with a person, as before - and they travel as what
            // the application knows them by. Anybody else's department goes out as null.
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
}
