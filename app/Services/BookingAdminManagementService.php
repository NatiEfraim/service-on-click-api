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



class BookingAdminManagementService
{
    use AuditsPermissionChanges;

    const MIN_LEN = 1;
    const MAX_LEN = 9;

    // The acting user is read live (Auth::user()) where needed: an instance can serve more than one request in tests or under Octane.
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
                    // The department of a רמ"ד תו"ב belongs on this screen: it is granted there and it scopes what they see.
                    'department:id,name',
                    'permissions' => function ($query) use ($permissionPrefixes) {
                        $query->where(function ($q) use ($permissionPrefixes) {
                            foreach ($permissionPrefixes as $permissionPrefix) {
                                $q->orWhere('name', 'like', $permissionPrefix . '%');
                            }
                        });
                    }
                ])->paginate(PaginationEnum::PER_PAGE->value);
            return UserWithPermissionIconResource::collection($users);
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    /**
     * The same people as getApprovers(), for a dropdown: all of them (not paged), only uuid and full_name, by name; with booking types,
     * only those holding a managing role on one of them.
     * @param array<int, int> $bookingTypeIds
     * @return array<int, array{uuid: string, full_name: ?string}>|HttpStatusCodeEnum
     */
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

    /**
     * The people with an approver management role the auth user may deal with: an admin manages their own unit only; neither side deals with
     * super admins, and an admin not with other admins. Optionally by a personal number or full name prefix.
     */
    private function approversQuery(?string $identifier): \Illuminate\Database\Eloquent\Builder
    {
        $roleIds = $this->getApproverManagementRoles()->map(fn(RoleEnum $roleEnum) => $roleEnum->value)->all();

        return User::whereHas('roles', function ($query) use ($roleIds) {
            $query->whereIn('id', $roleIds);
        })
            ->manageableBy(Auth::user())
            ->when(!$this->isSuperAdmin(), fn ($query) => $query->where('unit_id', Auth::user()->unit_id))
            ->when($identifier, function ($query, $identifier) {
                $query->where(function ($q) use ($identifier) {
                    $q->where('personal_number', 'like', $identifier . '%')
                        ->orWhere('full_name', 'like', $identifier . '%');
                });
            });
    }

    /** Booking types the auth user manages, with the user's approver role flags. @return array|HttpStatusCodeEnum */
    public function getApproverPermissions(string $userUuid): array|HttpStatusCodeEnum
    {
        try {

            // A super admin manages every booking type; an admin the types of their admin_{id} permissions, the ICT service desk
            // commander the ICT types of their admin_ict_{id} permissions. Parsed, not a prefix match: "admin_ict_20" is not "admin_".
            $bookingTypeIds = $this->isSuperAdmin()
                ? BookingTypeHasRole::query()->distinct()->pluck('booking_type_id')
                : collect(Auth::user()->validPermissionNames())
                    ->map(fn (string $name) => PermissionEnum::parsePermissionName($name))
                    ->filter(fn ($parsed) => $parsed !== null && in_array($parsed['permission'], [PermissionEnum::ADMIN, PermissionEnum::ADMIN_ICT], true))
                    ->map(fn ($parsed): int => $parsed['booking_type_id'])
                    ->unique()
                    ->values();


            $user = User::where('uuid', $userUuid)->with(['roles', 'permissions', 'department:id,name'])
                ->where('is_deleted', false)->first();

            // A person of another unit is not one an admin deals with, nor a super admin, nor (for an admin) an admin: they are not shown.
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

                // Roles linked to this booking type via booking_type_has_roles.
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

                // The requester flag: may this person open a request of the type (user_{id})? Only on a type whose requester is the plain user.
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
                // The flags that must be sent with a department_id (the רמ"ד תו"ב roles): read this instead of hard-coding roles.
                'department_required_flags' => DepartmentRules::flagsRequiringDepartment(),
                'user' => [
                    'full_name' => $user->full_name,
                    'personal_number' => $user->personal_number,
                    // The unit decides which departments may be offered (catalog.departments), and the current one is what the dialog shows.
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

    /** Assigns or revokes approver roles/permissions per booking type for a user. */
    public function assignApproverRole(array $validated = []): mixed
    {

        try {

            $approverManagementRoles = $this->getApproverManagementRoles();

            // Before the transaction: a refusal is audited, and that row would be rolled back inside it.
            $this->assertMayManage($validated);

            // The department of a רמ"ד תו"ב: refused here (nothing written) when the call would leave them without one.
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

                // The requester flag (optional, never required): grants or takes away the permission to open a request of the type. The user
                // role itself stays - everybody is at least a plain user - only user_{id} comes and goes.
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
            // A refusal, not a failure: nothing changed and the answer is the rule's own.
            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    /**
     * An admin grants roles only on booking types they administer and only to their own unit's people; the super admin anywhere.
     * A person who does not exist yet is created in the admin's unit, so only the booking types count.
     * @param array<string, mixed> $validated uuid or personal_number, and role_assignments
     */
    private function assertMayManage(array $validated): void
    {
        $admin = Auth::user();
        $target = $this->grantTargetOf($validated);

        if (!$this->isSuperAdmin()) {
            $administered = collect($admin->validPermissionNames())
                ->map(fn (string $name) => PermissionEnum::parsePermissionName($name))
                ->filter(fn ($parsed) => $parsed !== null && in_array($parsed['permission'], [PermissionEnum::ADMIN, PermissionEnum::ADMIN_ICT], true))
                ->map(fn ($parsed): int => $parsed['booking_type_id'])
                ->all();

            $outsideTypes = collect($validated['role_assignments'] ?? [])
                ->contains(fn (array $assignment): bool => !in_array((int) $assignment['booking_type_id'], $administered, true));

            if ($outsideTypes || ($target !== null && (int) $target->unit_id !== (int) $admin->unit_id)) {
                app(AuditService::class)->denied('user.permissions.change', 'user', $target?->actorId() ?? ($validated['personal_number'] ?? null), 'outside_admin_scope', $admin, ['unit_id' => $target?->unit_id]);

                throw new DomainError('ניתן להקצות הרשאות רק בתחומים שבניהולך ולמשתמשי היחידה שלך', 403);
            }

            // An admin never changes their own roles (they could widen their reach or lock themselves out).
            if ($target !== null && (int) $target->id === (int) $admin->id) {
                app(AuditService::class)->denied('user.permissions.change', 'user', $admin->actorId(), 'self_grant', $admin, ['unit_id' => $admin->unit_id]);

                throw new DomainError('לא ניתן לשנות את ההרשאות של עצמך', 403);
            }
        }

        // Nobody changes a super admin's roles or permissions, and an admin changes no admin's.
        $this->assertTargetManageable($target);
    }

    /**
     * The department this grant puts the person in, or null to leave the one they have. Refuses (422, audited) a department
     * that is not an active department of the person's unit, and a grant that would leave a רמ"ד תו"ב without a department -
     * the role scopes its holder by department and travels with it to the mobile app (DepartmentRules).
     * Called BEFORE the transaction, so a refusal writes nothing and its audit row survives.
     * @param array<string, mixed> $validated
     * @throws DomainError
     */
    private function departmentForGrant(array $validated): ?Department
    {
        $target = $this->grantTargetOf($validated);
        // A person who does not exist yet is created in the admin's unit (resolveApproverUser).
        $unitId = $target?->unit_id ?? Auth::user()?->unit_id;
        $chosen = ($validated['department_id'] ?? null) === null ? null : (int) $validated['department_id'];
        $department = null;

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

    /**
     * The department-requiring roles the person will hold AFTER this call: a flag that is true grants the control-officer
     * permission of its booking type, a false one takes it away, an absent one leaves what they have. Read from the booking
     * type's own control-officer role, exactly as the grant loop applies it, so a flag the type has no role for counts here
     * no more than it does there.
     * @param array<string, mixed> $validated
     * @return array<int, RoleEnum>
     */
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

    /**
     * Puts the person in the department the grant chose, inside the caller's transaction; nothing happens when no department
     * was sent or they are in it already. A department is never taken away here - that is the department endpoint's job
     * (PUT bookings-admin-management/users/{uuid}/department), so a screen that always posts the field cannot strip one.
     */
    private function putInDepartment(User $user, ?Department $department): void
    {
        $before = $user->department_id === null ? null : (int) $user->department_id;
        $after = $department === null ? null : (int) $department->id;

        if ($after === null || $before === $after) {
            return;
        }

        $user->forceFill(['department_id' => $after])->save();

        // The department travels with the role in the r2b users file (UsersExportService): the person waits for the next run.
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

    /** Finds the user by uuid or personal number; creates one when no uuid is sent and none exists. */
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

    /** Removes a role from the user if they hold no permissions for it. */
    private function cleanupRolePermissions(User $user, string $rolePrefix): void
    {

        $role = Role::where('name', $rolePrefix)->first();

        if ($role) {

            // Parsed, not a prefix match: "admin" must not count "admin_ict_20" (nor "approver" count "vice_approver_3").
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
