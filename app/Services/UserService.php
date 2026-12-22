<?php

namespace App\Services;

use App\Enums\BookingTypeEnum;
use App\Enums\HttpStatusCodeEnum;
use App\Enums\PaginationEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Http\Resources\CurrentUserResource;
use App\Http\Resources\UserResource;
use App\Models\BookingTypeHasRole;
use App\Models\Unit;
use App\Models\UnitHasBookingType;
use App\Models\User;
use App\Support\PeopleSearch;
use App\Traits\GrantsIctRequesterPermissions;
use Spatie\Permission\Models\Permission;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class UserService
{
    use GrantsIctRequesterPermissions;

    const MIN_LEN = 1;
    const MAX_LEN = 9;

    public function __construct(private readonly StorageService $storageService, private readonly VaticanService $vatican) {}

    public function user(): mixed
    {
        try {
            $user = User::where('id', Auth::id())->where('is_deleted', false)->with('roles')->first();

            if (is_null($user)) {
                return HttpStatusCodeEnum::NOT_FOUND;
            }

            return new CurrentUserResource($user);
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    public function index(?string $identifier = null): mixed
    {
        try {
            $query = User::with(['roles', 'permissions', 'unit', 'department', 'rank'])->where('is_deleted', false);

            $actor = Auth::user();
            $query->listedFor($actor);

            if (!$actor->isSuperAdmin()) {
                $query->where('unit_id', $actor->unit_id);
            }

            if (!is_null($identifier)) {
                $squashed = implode('', PeopleSearch::words($identifier));

                // A number longer than any personal number or ID number is a mistake, not a search.
                if (ctype_digit($squashed) && (strlen($squashed) < self::MIN_LEN || strlen($squashed) > self::MAX_LEN)) {
                    return HttpStatusCodeEnum::UNPROCESSABLE_ENTITY;
                }

                // Any part of the name or of the numbers, best matches first (2026-12-13) - one rule with get-approvers
                // and get-admins, and the web console's "בעלי תפקידים" tab.
                PeopleSearch::apply($query, $identifier);
            }

            return UserResource::collection($query->paginate(PaginationEnum::PER_PAGE->value));
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    public function store(array $data): mixed
    {
        try {
            $user = DB::transaction(function () use ($data): User {
                $user = User::create([
                    'personal_number' => $data['personal_number'],
                    'full_name' => $data['full_name'],
                    'phone' => $data['phone'] ?? null,
                    'unit_id' => $data['unit_id'] ?? null,
                    'department_id' => $data['department_id'] ?? null,
                    'is_deleted' => false,
                ]);

                $user->assignRole(RoleEnum::USER->value);
                $granted = $this->grantRequesterPermissions($user);

                app(AuditService::class)->record([
                    'action' => 'user.create',
                    'entity_type' => 'user',
                    'entity_id' => $user->actorId(),
                    'unit_id' => $user->unit_id,
                    'after' => [...$user->only(['personal_number', 'full_name', 'unit_id', 'department_id']), 'role' => RoleEnum::USER->toSpatieRoleName(), 'permissions' => $granted],
                ], Auth::user());

                return $user;
            });

            $user->load(['roles', 'permissions', 'unit', 'department']);

            return new UserResource($user);
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    public function findForLogin(array $personalNumbers): ?User
    {
        $priority = [
            RoleEnum::SUPER_ADMIN->toSpatieRoleName() => 0,
            RoleEnum::ADMIN->toSpatieRoleName() => 1,
            RoleEnum::APPROVER->toSpatieRoleName() => 2,
            RoleEnum::VICE_APPROVER->toSpatieRoleName() => 3,
            RoleEnum::USER->toSpatieRoleName() => 4,
        ];

        return User::whereIn('personal_number', array_values(array_unique(array_filter($personalNumbers))))
            ->with('roles')
            ->get()
            ->sortBy(fn ($user) => [
                (int) $user->is_deleted,
                $user->roles->map(fn ($role) => $priority[$role->name] ?? 5)->min() ?? 5,
            ])
            ->first();
    }

    public function findForAdfsLogin(string $personalNumber, ?string $usernameNumber = null): ?User
    {
        $user = $this->findForLogin([$personalNumber, $usernameNumber]);

        $vatican = is_null($user) || is_null($user->personal_id) || blank($user->full_name) ? $this->getUserFromVatican($personalNumber) : null;

        if (is_null($user) && !is_null($vatican['personal_id'] ?? null)) {
            $user = User::where('personal_id', $vatican['personal_id'])->first();
        }

        if ($user && $vatican) {
            $this->fillMissingDetails($user, $vatican);
        }


        if ($user) {
            $this->ensureIctRequesterPermissions($user);
        }

        return $user;
    }

    private function fillMissingDetails(User $user, array $vatican): void
    {
        $fromVatican = [
            'personal_number' => preg_match('/^\d{7,8}$/', $vatican['personal_number']) === 1 ? $vatican['personal_number'] : null,
            'personal_id' => $vatican['personal_id'],
            'full_name' => $vatican['full_name'],
        ];

        foreach ($fromVatican as $column => $value) {
            if (!blank($user->{$column}) || blank($value)) {
                continue;
            }

            if ($column !== 'full_name' && User::where($column, $value)->exists()) {
                Log::warning("Login: the {$column} Vatican gave for user {$user->id} belongs to another user, so it was not filled in.");
                continue;
            }

            $user->{$column} = $value;
        }

        if ($user->isDirty()) {
            $user->save();
        }
    }

    /** @param array<int, BookingTypeEnum> $except types left out of the permissions (grantRequesterPermissions()) */
    public function ensureUserRole(User $user, array $except = []): void
    {
        if ($user->roles()->doesntExist()) {
            $user->assignRole(RoleEnum::USER->value);
            $this->grantRequesterPermissions($user, $except);
        }
    }

    public function requesterBookingTypeIdsOfUnit(?int $unitId): array
    {
        if ($unitId === null) {
            return [];
        }

        return BookingTypeHasRole::query()
            ->where('role_id', RoleEnum::USER->value)
            ->whereIn('booking_type_id', UnitHasBookingType::query()->where('unit_id', $unitId)->select('booking_type_id'))
            ->orderBy('booking_type_id')
            ->pluck('booking_type_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * user_{id} on every type of the person's unit that takes a plain requester, as far as they do not have it yet.
     * @param array<int, BookingTypeEnum> $except types left out: the Vatican sync leaves car booking to the person's
     *     rank (VaticanSyncService::grantCarBookingByRank())
     * @return array<int, string> the permissions given
     */
    public function grantRequesterPermissions(User $user, array $except = []): array
    {
        $exceptIds = array_map(fn (BookingTypeEnum $type): int => (int) $type->getBookingTypeId(), $except);
        $typeIds = array_values(array_diff($this->requesterBookingTypeIdsOfUnit($user->unit_id === null ? null : (int) $user->unit_id), $exceptIds));

        if ($typeIds === []) {
            return [];
        }

        $owned = $user->getAllPermissions()->pluck('name')->all();
        $permissions = Permission::query()
            ->whereIn('name', array_map(fn (int $id): string => PermissionEnum::USER->keyForId($id), $typeIds))
            ->whereNotIn('name', $owned)
            ->get();

        if ($permissions->isEmpty()) {
            return [];
        }

        $user->givePermissionTo($permissions);

        if (collect($typeIds)->contains(fn (int $id): bool => !BookingTypeEnum::isWebOnlyId($id))) {
            $user->markRolesChanged();
        }

        return $permissions->pluck('name')->sort()->values()->all();
    }

    /**
     * A person as Vatican has them, for the new-user dialog, with `system_unit`: the row of `units` Vatican's unit of the
     * person is (found by its Vatican id, else by its name) - in the system or only on Vatican's list - or null.
     */
    public function lookupFromVatican(string $personalNumber): HttpStatusCodeEnum|array
    {
        $person = $this->vatican->person($personalNumber);

        if ($person instanceof HttpStatusCodeEnum) {
            return $person;
        }

        return [...$person, 'system_unit' => $this->unitOfVatican($person['unit_vatican_id'] ?? null, $person['unit'] ?? null)];
    }

    /** @return ?array{id: int, name: string, vatican_name: string, in_system: bool} */
    private function unitOfVatican(?string $vaticanId, ?string $name): ?array
    {
        $units = Unit::withVatican()->whereNotNull('vatican_id')->get(['id', 'name', 'internal_name', 'name_en', 'application_name', 'vatican_id', 'vatican_name', 'in_system', 'is_deleted']);
        // Quotes, gershayim and spaces ignored: חט"ל 99 and חט״ל 99 are the same unit.
        $key = fn (?string $text): string => preg_replace('/["\'\x{05F3}\x{05F4}\s]+/u', '', (string) $text) ?? '';

        $unit = ($vaticanId !== null ? $units->firstWhere('vatican_id', $vaticanId) : null)
            ?? ($name !== null && $key($name) !== '' ? $units->first(fn (Unit $row): bool => $key($row->vatican_name) === $key($name)) : null);

        if ($unit === null) {
            return null;
        }

        $inSystem = (bool) $unit->in_system && !$unit->is_deleted;

        return [
            'id' => (int) $unit->id,
            'name' => $inSystem ? $unit->displayName() : (string) $unit->vatican_name,
            'vatican_name' => (string) $unit->vatican_name,
            'in_system' => $inSystem,
        ];
    }

    private function getUserFromVatican(string $personalNumber): ?array
    {
        $person = $this->vatican->person($personalNumber);

        return $person instanceof HttpStatusCodeEnum ? null : $person;
    }

    public function idsByPersonalId(array $unitIdByPersonalId): array
    {
        if ($unitIdByPersonalId === []) {
            return [];
        }

        $userIds = User::whereIn('personal_id', array_map('strval', array_keys($unitIdByPersonalId)))
            ->pluck('id', 'personal_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($unitIdByPersonalId as $personalId => $unitId) {
            $personalId = (string) $personalId;

            if (isset($userIds[$personalId])) {
                continue;
            }

            try {
                $userIds[$personalId] = User::create([
                    'personal_id' => $personalId,
                    'unit_id' => $unitId,
                    'is_deleted' => false,
                ])->id;
            } catch (UniqueConstraintViolationException) {
                // Another job saved this person a moment ago.
                $userIds[$personalId] = (int) User::where('personal_id', $personalId)->value('id');
            }
        }

        return $userIds;
    }

    public static function normalizePersonalId(mixed $value): ?string
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }

        $digits = trim((string) $value);

        if (preg_match('/^\d{1,9}$/', $digits) !== 1 || trim($digits, '0') === '') {
            return null;
        }

        return str_pad($digits, 9, '0', STR_PAD_LEFT);
    }
}
