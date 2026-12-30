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
use App\Models\Rank;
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

    public function index(?string $identifier = null, bool $inactive = false): mixed
    {
        try {
            $query = User::with(['roles', 'permissions', 'unit', 'department', 'rank']);

            $actor = Auth::user();
            $query->listedFor($actor);

            if ($inactive && !$actor->isSuperAdmin()) {
                return HttpStatusCodeEnum::FORBIDDEN;
            }

            if ($inactive) {
                $query->where('is_deleted', true)->orderBy('is_exported_role')->orderByDesc('updated_at');
            } elseif ($actor->isSuperAdmin()) {
                $query->where(fn ($listed) => $listed->where('is_deleted', false)->orWhere('is_exported_role', false))->orderBy('is_deleted');
            } else {
                $query->where('is_deleted', false)->where('unit_id', $actor->unit_id);
            }

            if (!is_null($identifier)) {
                $squashed = implode('', PeopleSearch::words($identifier));

                if (ctype_digit($squashed) && (strlen($squashed) < self::MIN_LEN || strlen($squashed) > self::MAX_LEN)) {
                    return HttpStatusCodeEnum::UNPROCESSABLE_ENTITY;
                }

                PeopleSearch::apply($query, $identifier);
            } elseif ($actor->isSuperAdmin()) {
                $query->orderBy('id');
            }

            return UserResource::collection($query->paginate(PaginationEnum::PER_PAGE->value));
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    public function newUserFromVatican(string $personalNumber): ?array
    {
        $person = $this->vatican->isConfigured() ? $this->vatican->person($personalNumber) : HttpStatusCodeEnum::NOT_FOUND;

        if ($person instanceof HttpStatusCodeEnum) {
            return $person === HttpStatusCodeEnum::NOT_FOUND ? [] : null;
        }

        $rank = Rank::ofVatican($person['rank_vatican_id'], $person['rank']);

        if ($rank === null && filled($person['rank'])) {
            Log::warning("New user: Vatican gave the rank {$person['rank']}, which is not in the ranks table: run vatican:sync-ranks.");
        }

        return array_filter([
            'full_name' => filled($person['first_name']) && filled($person['surname']) ? $person['full_name'] : null,
            'phone' => $person['phone'],
            'personal_id' => $person['personal_id'],
            'rank_id' => $rank?->id,
        ], fn (mixed $value): bool => filled($value));
    }

    public function store(array $typed, array $fromVatican = []): mixed
    {
        try {
            $user = DB::transaction(function () use ($typed, $fromVatican): User {
                $isAddedByHand = $fromVatican === [];
                $personalId = $fromVatican['personal_id'] ?? $typed['personal_id'] ?? null;
                $returning = $isAddedByHand ? User::inactiveWithNumber($typed['personal_number']) : null;
                $user = $returning
                    ?? ($personalId === null ? null : User::query()->where('personal_id', $personalId)->whereNull('personal_number')->first())
                    ?? new User();
                $recorded = ['personal_number', 'full_name', 'unit_id', 'department_id', 'rank_id', ...($returning === null ? [] : ['phone', 'is_deleted'])];
                $before = $returning?->only($recorded);

                $user->fill([
                    'personal_number' => $typed['personal_number'],
                    'personal_id' => $personalId ?? $user->personal_id,
                    'full_name' => $fromVatican['full_name'] ?? $typed['full_name'],
                    'phone' => $fromVatican['phone'] ?? $typed['phone'] ?? ($returning === null ? $user->phone : null),
                    'unit_id' => $typed['unit_id'] ?? null,
                    'department_id' => $typed['department_id'] ?? null,
                    'rank_id' => $fromVatican['rank_id'] ?? null,
                    'is_rank_from_vatican' => isset($fromVatican['rank_id']),
                    'is_added_by_hand' => $isAddedByHand,
                    'is_deleted' => false,
                ])->save();

                $user->assignRole(RoleEnum::USER->value);
                $granted = $this->grantRequesterPermissions($user);

                app(AuditService::class)->record([
                    'action' => $returning === null ? 'user.create' : 'user.return',
                    'entity_type' => 'user',
                    'entity_id' => $user->actorId(),
                    'unit_id' => $user->unit_id,
                    'before' => $before,
                    'after' => [...$user->only($recorded), 'role' => RoleEnum::USER->toSpatieRoleName(), 'permissions' => $granted],
                ], Auth::user());

                return $user;
            });

            $user->load(['roles', 'permissions', 'unit', 'department', 'rank']);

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

    public function grantRequesterPermissions(User $user, array $except = []): array
    {
        $typeIds = array_values(array_diff($this->requesterBookingTypeIdsOfUnit($user->unit_id === null ? null : (int) $user->unit_id), $this->typeIds($except)));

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

    public function moveRequesterPermissions(User $user, ?int $fromUnitId): void
    {
        $staying = [...$this->requesterBookingTypeIdsOfUnit((int) $user->unit_id), ...$this->typeIds(BookingTypeEnum::ictCases())];

        $user->revokePermissionTo($user->getDirectPermissions()->filter(function (Permission $permission) use ($staying): bool {
            $parsed = PermissionEnum::parsePermissionName($permission->name);

            return $parsed !== null && $parsed['permission'] === PermissionEnum::USER && !in_array($parsed['booking_type_id'], $staying, true);
        }));

        $this->grantRequesterPermissions($user, $this->requesterBookingTypeIdsOfUnit($fromUnitId));
    }

    private function typeIds(array $types): array
    {
        return array_map(fn (BookingTypeEnum|int $type): int => is_int($type) ? $type : (int) $type->getBookingTypeId(), $types);
    }

    public function lookupFromVatican(string $personalNumber): HttpStatusCodeEnum|array
    {
        $person = $this->vatican->person($personalNumber);

        if ($person instanceof HttpStatusCodeEnum) {
            return $person;
        }

        return [...$person, 'system_unit' => $this->unitOfVatican($person['unit_vatican_id'] ?? null, $person['unit'] ?? null)];
    }

    private function unitOfVatican(?string $vaticanId, ?string $name): ?array
    {
        $unit = Unit::ofVatican($vaticanId, $name);

        if ($unit === null) {
            return null;
        }

        $inSystem = (bool) $unit->in_system && !$unit->is_deleted;

        return [
            'id' => (int) $unit->id,
            'name' => $inSystem ? $unit->displayName() : (string) $unit->vatican_name,
            'vatican_id' => (string) $unit->vatican_id,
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
