<?php

namespace App\Services;

use App\Domain\Org\DepartmentRules;
use App\Enums\BookingTypeEnum;
use App\Enums\HttpStatusCodeEnum;
use App\Enums\PaginationEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Enums\UnitEnum;
use App\Models\BookingType;
use App\Exceptions\DomainError;
use App\Models\BookingTypeHasRole;
use App\Models\Department;
use App\Traits\AuditsPermissionChanges;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use App\Http\Resources\UserWithPermissionIconResource;
use App\Models\User;
use App\Support\PeopleSearch;



class BookingAdminManagementService
{
    use AuditsPermissionChanges;

    const MIN_LEN = 1;
    const MAX_LEN = 9;

    public function __construct(private readonly StorageService $storageService)
    {
    }


    public function getApprovers(?string $identifier = null): HttpStatusCodeEnum|\Illuminate\Http\Resources\Json\AnonymousResourceCollection|array
    {
        try {
            $roles = $this->getApproverManagementRoles();
            $permissionPrefixes = $roles->map(fn(RoleEnum $roleEnum) => $roleEnum->toPermissionEnum()->value)->all();

            $users = $this->approversQuery($identifier)
                ->with([
                    'roles',
                    // internal_name AND name: Unit::displayName() reads both.
                    'unit:id,internal_name,name',
                    'department:id,name',
                    'permissions' => function ($query) use ($permissionPrefixes) {
                        $query->where(function ($q) use ($permissionPrefixes) {
                            foreach ($permissionPrefixes as $permissionPrefix) {
                                $q->orWhere('name', 'like', $permissionPrefix . '%');
                            }
                        });
                    }
                ])->where('is_deleted', false)->paginate(PaginationEnum::PER_PAGE->value);
            return UserWithPermissionIconResource::collection($users);
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    public function getHandlers(array $bookingTypeIds = []): array|HttpStatusCodeEnum
    {
        try {
            $query = $this->approversQuery(null);

            if ($bookingTypeIds !== []) {
                $permissionNames = $this->getApproverManagementRoles()
                    ->flatMap(fn (RoleEnum $role): array => array_map(fn (int $bookingTypeId): ?string => $role->toPermissionEnum()->keyForId($bookingTypeId), $bookingTypeIds))
                    ->all();

                $query->whereHas('permissions', fn ($permissions) => $permissions->whereIn('name', $permissionNames));
            }

            return $query->orderBy('full_name')->orderBy('id')->get(['id', 'uuid', 'full_name'])
                ->map(fn (User $user): array => ['uuid' => $user->uuid, 'full_name' => $user->full_name])
                ->all();
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    private function approversQuery(?string $identifier): \Illuminate\Database\Eloquent\Builder
    {
        $roleIds = $this->getApproverManagementRoles()->map(fn(RoleEnum $roleEnum) => $roleEnum->value)->all();

        return User::whereHas('roles', function ($query) use ($roleIds) {
            $query->whereIn('id', $roleIds);
        })
            ->listedFor(Auth::user())
            ->when(!$this->isSuperAdmin(), fn ($query) => $query->where('unit_id', Auth::user()->unit_id))
            // Any part of the name or of the numbers, best matches first (2026-12-13) - the rule of /users and get-admins.
            ->when(trim((string) $identifier) !== '', fn ($query) => PeopleSearch::apply($query, (string) $identifier));
    }

    public function getApproverPermissions(string $userUuid): array|HttpStatusCodeEnum
    {
        try {

            $bookingTypeIds = $this->isSuperAdmin()
                ? BookingTypeHasRole::query()->distinct()->pluck('booking_type_id')
                : collect($this->commandedBookingTypeIds());


            $user = User::where('uuid', $userUuid)->with(['roles', 'permissions', 'department:id,name'])
                ->where('is_deleted', false)->first();

            if (!$user || !$user->isManageableBy(Auth::user()) || (!$this->isSuperAdmin() && (int) $user->unit_id !== (int) Auth::user()->unit_id)) {
                return HttpStatusCodeEnum::BAD_REQUEST;
            }

            $approverManagementRoles = $this->getApproverManagementRoles();
            $userPermissionNames = $user->getAllPermissions()->pluck('name')->all();

            $bookingTypes = BookingType::whereIn('id', $bookingTypeIds)
                ->where('id', '!=', BookingTypeEnum::EQUIPMENT_BOOKING->getBookingTypeId())
                ->where('is_outsource', false)
                ->with('roles')
                ->get();

            $result = $bookingTypes->map(function ($bookingType) use ($user, $approverManagementRoles, $userPermissionNames): array {

                $bookingTypeId = $bookingType['id'];

                $applicableRoleNames = $bookingType->roles->pluck('name');

                $flags = $approverManagementRoles
                    ->filter(fn(RoleEnum $roleEnum) => $applicableRoleNames->contains($roleEnum->toSpatieRoleName()))
                    ->mapWithKeys(function (RoleEnum $roleEnum) use ($user, $bookingTypeId) {
                        $permissionName = $roleEnum->toPermissionEnum()->keyForId($bookingTypeId);

                        return [
                            'is_' . $roleEnum->toSpatieRoleName() => $permissionName
                                ? (optional($user)->hasPermissionTo($permissionName) ?? false)
                                : false,
                        ];
                    })
                    ->all();

                if ($applicableRoleNames->contains(RoleEnum::USER->toSpatieRoleName())) {
                    $flags['is_user'] = in_array(PermissionEnum::USER->keyForId((int) $bookingTypeId), $userPermissionNames, true);
                }

                return array_merge(
                    [
                        'booking_type_id' => $bookingTypeId,
                        'name' => $bookingType['name'],
                        'display_name' => 'ניהול ' . $bookingType['display_name'],
                        'icon' => $bookingType['icon'] ?? null,
                    ],
                    $flags,
                );
            });

            return [
                'role_options' => $approverManagementRoles
                    ->mapWithKeys(fn(RoleEnum $roleEnum) => [$roleEnum->toSpatieRoleName() => $roleEnum->value])
                    ->all(),
                'department_required_flags' => DepartmentRules::flagsRequiringDepartment(),
                'user' => [
                    'full_name' => $user->full_name,
                    'personal_number' => $user->personal_number,
                    'unit_id' => $user->unit_id === null ? null : (int) $user->unit_id,
                    'department_id' => $user->department_id === null ? null : (int) $user->department_id,
                    'department_name' => $user->department?->name,
                ],
                'permissions' => $result->toArray(),
            ];
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    public function assignApproverRole(array $validated = []): mixed
    {

        try {

            $approverManagementRoles = $this->getApproverManagementRoles();

            $this->assertMayManage($validated);

            $department = $this->departmentForGrant($validated);

            DB::beginTransaction();

            $user = $this->resolveApproverUser(validated: $validated);

            if (is_null($user)) {
                DB::rollBack();
                return HttpStatusCodeEnum::BAD_REQUEST;
            }

            $permissionsBefore = $this->permissionNamesOf($user);

            foreach ($validated['role_assignments'] as $assignment) {
                $bookingTypeId = $assignment['booking_type_id'];

                $applicableRoleIds = BookingTypeHasRole::query()
                    ->where('booking_type_id', $bookingTypeId)
                    ->pluck('role_id')
                    ->map(fn($id) => (int) $id);

                foreach ($approverManagementRoles as $roleEnum) {
                    if (!$applicableRoleIds->contains($roleEnum->value)) {
                        continue;
                    }

                    $flagKey = 'is_' . $roleEnum->toSpatieRoleName();

                    if (!array_key_exists($flagKey, $assignment)) {
                        continue;
                    }

                    $isGranted = (bool) $assignment[$flagKey];

                    $role = Role::where('id', $roleEnum->value)->first();
                    $permissionName = $roleEnum->toPermissionEnum()->keyForId($bookingTypeId);
                    $permission = $permissionName
                        ? Permission::where('name', $permissionName)->first()
                        : null;

                    if (!$role || !$permission) {
                        DB::rollBack();
                        return HttpStatusCodeEnum::UNPROCESSABLE_ENTITY;
                    }

                    if ($isGranted) {
                        $user->assignRole($role);
                        $user->givePermissionTo($permission);
                    } else {
                        $user->revokePermissionTo($permission);
                    }
                }

                if (array_key_exists('is_user', $assignment) && $applicableRoleIds->contains(RoleEnum::USER->value)) {
                    $requesterPermission = Permission::where('name', PermissionEnum::USER->keyForId((int) $bookingTypeId))->first();

                    if (!$requesterPermission) {
                        DB::rollBack();
                        return HttpStatusCodeEnum::UNPROCESSABLE_ENTITY;
                    }

                    if ((bool) $assignment['is_user']) {
                        $user->givePermissionTo($requesterPermission);
                    } else {
                        $user->revokePermissionTo($requesterPermission);
                    }
                }
            }

            foreach ($approverManagementRoles as $roleEnum) {
                $this->cleanupRolePermissions(user: $user, rolePrefix: $roleEnum->toPermissionEnum()->trimSuffix());
            }

            $this->putInDepartment($user, $department);

            $this->auditPermissionChange($user, $permissionsBefore, $validated['reason'] ?? null);

            DB::commit();
            return $this->getApprovers(identifier: $user->personal_number);

        } catch (DomainError $e) {
            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    private function assertMayManage(array $validated): void
    {
        $admin = Auth::user();
        $target = $this->grantTargetOf($validated);

        if (!$this->isSuperAdmin()) {
            $administered = $this->commandedBookingTypeIds();

            $outsideTypes = collect($validated['role_assignments'] ?? [])
                ->contains(fn (array $assignment): bool => !in_array((int) $assignment['booking_type_id'], $administered, true));

            if ($outsideTypes || ($target !== null && (int) $target->unit_id !== (int) $admin->unit_id)) {
                app(AuditService::class)->denied('user.permissions.change', 'user', $target?->actorId() ?? ($validated['personal_number'] ?? null), 'outside_admin_scope', $admin, ['unit_id' => $target?->unit_id]);

                throw new DomainError('ניתן להקצות הרשאות רק בתחומים שבניהולך ולמשתמשי היחידה שלך', 403);
            }

            // A personal number nobody has yet would make a new person: that is the super admin's alone (2026-12-22).
            if ($target === null) {
                app(AuditService::class)->denied('user.create', 'user', $validated['personal_number'] ?? null, 'no_permission', $admin, ['unit_id' => $admin->unit_id]);

                throw new DomainError('יצירת משתמש חדש שמורה למנהל מערכת', 403);
            }

            if ($target !== null && (int) $target->id === (int) $admin->id) {
                app(AuditService::class)->denied('user.permissions.change', 'user', $admin->actorId(), 'self_grant', $admin, ['unit_id' => $admin->unit_id]);

                throw new DomainError('לא ניתן לשנות את ההרשאות של עצמך', 403);
            }
        }

        $this->assertTargetManageable($target);
    }

    private function departmentForGrant(array $validated): ?Department
    {
        $target = $this->grantTargetOf($validated);
        $unitId = $target?->unit_id ?? Auth::user()?->unit_id;
        $chosen = ($validated['department_id'] ?? null) === null ? null : (int) $validated['department_id'];
        $department = null;

        // A person's department is the super admin's to change (2026-12-22): a commander grants roles only, so a
        // department sent with a grant must be the one the person already has.
        if ($chosen !== null && !$this->isSuperAdmin() && $chosen !== ($target?->department_id === null ? null : (int) $target->department_id)) {
            app(AuditService::class)->denied('user.department.change', 'user', $target?->actorId() ?? ($validated['personal_number'] ?? null), 'no_permission', Auth::user(), ['unit_id' => $unitId]);

            throw new DomainError('שינוי מחלקה שמור למנהל מערכת', 403);
        }

        if ($chosen !== null) {
            $department = Department::query()->where('id', $chosen)->where('unit_id', $unitId)->where('is_active', true)->first()
                ?? throw new DomainError('המחלקה אינה שייכת ליחידה של המשתמש', 422);
        }

        if ($error = DepartmentRules::refuseForControlOfficer($department ?? $target?->department, $this->controlOfficerRolesAfter($target, $validated))) {
            app(AuditService::class)->denied(
                'user.permissions.change',
                'user',
                $target?->actorId() ?? ($validated['personal_number'] ?? null),
                'department_required',
                Auth::user(),
                ['unit_id' => $unitId],
            );

            throw new DomainError($error, 422);
        }

        return $department;
    }

    private function controlOfficerRolesAfter(?User $target, array $validated): array
    {
        $byValue = [];

        foreach ($target === null ? [] : DepartmentRules::heldRolesRequiringDepartment($target) as $roleEnum) {
            $byValue[$roleEnum->value] = $roleEnum;
        }

        foreach ((array) ($validated['role_assignments'] ?? []) as $assignment) {
            $roleEnum = is_array($assignment) ? RoleEnum::controlOfficerRoleForBookingType((int) ($assignment['booking_type_id'] ?? 0)) : null;

            if ($roleEnum === null || !array_key_exists('is_' . $roleEnum->toSpatieRoleName(), $assignment)) {
                continue;
            }

            if ((bool) $assignment['is_' . $roleEnum->toSpatieRoleName()]) {
                $byValue[$roleEnum->value] = $roleEnum;
            } else {
                unset($byValue[$roleEnum->value]);
            }
        }

        return array_values($byValue);
    }

    private function putInDepartment(User $user, ?Department $department): void
    {
        $before = $user->department_id === null ? null : (int) $user->department_id;
        $after = $department === null ? null : (int) $department->id;

        if ($after === null || $before === $after) {
            return;
        }

        $user->forceFill(['department_id' => $after])->save();

        $user->markRolesChanged();

        app(AuditService::class)->record([
            'action' => 'user.department.change',
            'entity_type' => 'user',
            'entity_id' => $user->actorId(),
            'unit_id' => $user->unit_id,
            'before' => ['department_id' => $before],
            'after' => ['department_id' => $after],
        ], Auth::user());
    }

    private function isSuperAdmin(): bool
    {
        return Auth::user()->hasRole(RoleEnum::SUPER_ADMIN->toSpatieRoleName());
    }

    /**
     * The booking types the signed-in commander owns - as מפקד מחנה, מפקד תקשוב or מפקד ביטחון מידע. Both the roles
     * screen and the grant check read it: a commander hands out roles inside their own system and nowhere else.
     *
     * @return array<int, int>
     */
    private function commandedBookingTypeIds(): array
    {
        return collect(Auth::user()->validPermissionNames())
            ->map(fn (string $name) => PermissionEnum::parsePermissionName($name))
            ->filter(fn ($parsed) => $parsed !== null && in_array($parsed['permission'], PermissionEnum::commanderCases(), true))
            ->map(fn ($parsed): int => $parsed['booking_type_id'])
            ->unique()
            ->values()
            ->all();
    }

    private function resolveApproverUser(array $validated): ?User
    {
        if (!empty($validated['uuid'])) {
            return User::with(['roles', 'permissions'])
                ->where('uuid', $validated['uuid'])
                ->first();
        }

        $personalNumber = $validated['personal_number'] ?? null;

        if (is_null($personalNumber)) {
            return null;
        }

        $user = User::with(['roles', 'permissions'])
            ->where('personal_number', $personalNumber)
            ->first();

        if (!is_null($user)) {
            return $user;
        }

        $user = User::create([
            'uuid' => (string) Str::uuid(),
            'full_name' => $validated['full_name'] ?? null,
            'personal_number' => $personalNumber,
            'phone' => $validated['phone'] ?? null,
            'unit_id' => Auth::user()?->unit_id,
            'is_deleted' => false,
        ]);

        return $user->load(['roles', 'permissions']);
    }

    /** Roles shared by the approver management methods. */
    private function getApproverManagementRoles(): Collection
    {
        return BookingTypeHasRole::approverManagementRoleEnums();
    }

    private function cleanupRolePermissions(User $user, string $rolePrefix): void
    {

        $role = Role::where('name', $rolePrefix)->first();

        if ($role) {

            $hasPermissions = $user->permissions->contains(function ($permission) use ($rolePrefix) {
                $parsed = PermissionEnum::parsePermissionName($permission->name);

                return $parsed !== null && $parsed['permission']->trimSuffix() === $rolePrefix;
            });

            if (!$hasPermissions) {
                $user->removeRole($role);
            }
        }
    }
}
