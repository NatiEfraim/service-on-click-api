<?php

namespace App\Models;

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Support\PermissionRules;
use App\Traits\MarksExportedRows;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Passport\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, HasRoles, MarksExportedRows;

    protected string $guard_name = "passport";

    /** @var ?array<int, string> */
    private ?array $workflowPermissionNames = null;

    protected $fillable = [
        'uuid',
        'full_name',
        'personal_number',
        'personal_id',
        'phone',
        'unit_id',
        'department_id',
        'rank_id',
        'is_rank_from_vatican',
        'is_deleted',
    ];

    protected $hidden = [
        'updated_at',
        'created_at',
        'is_deleted',
        'is_exported_role',
    ];

    protected $casts = [
        'is_deleted' => 'boolean',
        'is_exported_role' => 'boolean',
        'in_app' => 'boolean',
        'is_rank_from_vatican' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (User $user) {
            if (empty($user->uuid)) {
                $user->uuid = (string) Str::uuid();
            }
        });
    }

    /** MarksExportedRows: the flag of the users file. */
    protected static function exportFlag(): string
    {
        return 'is_exported_role';
    }

    /** MarksExportedRows: the fields of the users file. The roles are in other tables: whoever changes them calls markRolesChanged(). */
    protected static function exportedFields(): array
    {
        return ['personal_id', 'phone', 'unit_id', 'department_id'];
    }

    public function booking()
    {
        return $this->hasMany(Booking::class);
    }

    public function applicationLog()
    {
        return $this->hasMany(ApplicationLog::class);
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    public function department()
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    /** The person's rank, one of Vatican's (vatican:sync-users fills rank_id); null while Vatican gives none. */
    public function rank()
    {
        return $this->belongsTo(Rank::class, 'rank_id');
    }

    public function actorId(): ?string
    {
        return $this->personal_number ?? $this->personal_id;
    }

    public function viceApproverHasBooking()
    {
        return $this->hasMany(ViceApproverHasBooking::class);
    }

    public function comments()
    {
        return $this->hasMany(Comment::class);
    }

    public function getRoleEnum(): ?RoleEnum
    {
        $role = $this->getRoleNames()->first();

        return $role ? RoleEnum::fromSpatieRole($role) : null;
    }

    /**
     * Roles this user may not change on somebody else, and a commander does not even see. Nobody changes a super admin
     * through the API (the super admin sees the others, scopeListedFor()); the three system commanders are invisible to
     * each other, since only the super admin appoints a commander; and the ביטחון מידע officer answers to the ביטחון
     * מידע commander alone, who needs to appoint and remove them.
     */
    public function unmanageableRoleNames(): array
    {
        $names = [RoleEnum::SUPER_ADMIN->toSpatieRoleName()];

        if ($this->isSuperAdmin()) {
            return $names;
        }

        foreach (RoleEnum::commanderRoles() as $commander) {
            $names[] = $commander->toSpatieRoleName();
        }

        if (!$this->hasRole(RoleEnum::ADMIN_INFOSEC->toSpatieRoleName())) {
            $names[] = RoleEnum::INFOSEC_OFFICER->toSpatieRoleName();
        }

        return $names;
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole(RoleEnum::SUPER_ADMIN->toSpatieRoleName());
    }

    /**
     * Whom this person may change. The super admin: everybody but a super admin. A commander: the people under them -
     * those who work in their own system, and those who work in none (plain requesters, and people with no role yet).
     * Somebody who works only in another commander's system is that commander's (decided 2026-12-21).
     */
    public function scopeManageableBy(Builder $query, User $actor): Builder
    {
        $query->whereDoesntHave('roles', fn (Builder $roles) => $roles->whereIn('name', $actor->unmanageableRoleNames()));

        if ($actor->isSuperAdmin()) {
            return $query;
        }

        $own = array_values(array_filter(
            RoleEnum::commanderRoles(),
            fn (RoleEnum $commander): bool => $actor->hasRole($commander->toSpatieRoleName()),
        ));

        return $query->where(fn (Builder $under) => $under
            ->workingUnder($own)
            ->orWhereNot(fn (Builder $inNoSystem) => $inNoSystem->workingUnder(RoleEnum::commanderRoles())));
    }

    /**
     * The people who hold a role under one of these commanders (RoleEnum::rolesUnder()). VICE_APPROVER belongs to two
     * systems, so it counts by the booking types it was given on, not by the role itself.
     *
     * @param array<int, RoleEnum> $commanders
     */
    public function scopeWorkingUnder(Builder $query, array $commanders): Builder
    {
        return $query->where(function (Builder $works) use ($commanders): void {
            $works->whereRaw('1 = 0');

            foreach ($commanders as $commander) {
                $roles = array_filter($commander->rolesUnder(), fn (RoleEnum $role): bool => $role !== RoleEnum::VICE_APPROVER);

                $works->orWhereHas('roles', fn (Builder $held) => $held
                    ->whereIn('name', array_map(fn (RoleEnum $role): string => $role->toSpatieRoleName(), $roles)));

                if (in_array(RoleEnum::VICE_APPROVER, $commander->rolesUnder(), true)) {
                    $works->orWhereHas('permissions', fn (Builder $held) => $held->whereIn('name', array_map(
                        fn (int $bookingTypeId): ?string => PermissionEnum::VICE_APPROVER->keyForId($bookingTypeId),
                        $commander->commandedDomain()?->bookingTypeIds() ?? [],
                    )));
                }
            }
        });
    }

    /**
     * Who shows in the people lists of this person: everybody they may change and, for the super admin, the other super
     * admins too - to be seen only.
     */
    public function scopeListedFor(Builder $query, User $actor): Builder
    {
        return $actor->isSuperAdmin() ? $query : $query->manageableBy($actor);
    }

    /** The rule of scopeManageableBy() for one person: what the lists offer to change is exactly what the server lets through. */
    public function isManageableBy(User $actor): bool
    {
        return static::query()->whereKey($this->getKey())->manageableBy($actor)->exists();
    }

    /**
     * Who may change this person's details - phone, rank (while Vatican gives none), unit and department (2026-12-22): whoever
     * may manage them, and a super admin for everybody, the super admins too. Roles and permissions keep isManageableBy().
     */
    public function detailsEditableBy(User $actor): bool
    {
        return $actor->isSuperAdmin() || $this->isManageableBy($actor);
    }

    /** The person goes out in the next users file, with everything they hold by then. */
    public function markRolesChanged(): void
    {
        $this->markChanged();
    }

    /**
     * markRolesChanged() for everybody of one unit or one department at once: the users file carries the unit's and
     * the department's application id, so when one of those changes, each of its people has a new value to send.
     */
    public static function markRolesChangedFor(string $column, int $id): int
    {
        return static::markWaiting(static::query()->where($column, $id)->pluck('id')->all());
    }

    /** @param array<int, string|null> $versions user id => the raw updated_at the export read */
    public static function markRolesExported(array $versions): int
    {
        return static::markExported($versions);
    }

    public function validPermissionNames(): array
    {
        return app(PermissionRules::class)->onlyValid($this->getAllPermissions()->pluck('name'));
    }

    public function isDepartmentScopedControlOfficer(int $bookingTypeId): bool
    {
        $controlOfficerRole = RoleEnum::controlOfficerRoleForBookingType($bookingTypeId);

        if ($controlOfficerRole === null || $this->hasRole(RoleEnum::SUPER_ADMIN->toSpatieRoleName())) {
            return false;
        }

        $names = $this->validPermissionNames();

        if (!in_array($controlOfficerRole->toPermissionEnum()->keyForId($bookingTypeId), $names, true)) {
            return false;
        }

        foreach ([PermissionEnum::VICE_APPROVER, PermissionEnum::APPROVER, PermissionEnum::ADMIN] as $higherPermission) {
            if (in_array($higherPermission->keyForId($bookingTypeId), $names, true)) {
                return false;
            }
        }

        return true;
    }

    public function permissionNamesForBooking(array $permissionNames, Booking $booking): array
    {
        if ($booking->isInDepartmentOf($this)) {
            return $permissionNames;
        }

        $bookingTypeId = (int) $booking->booking_type_id;
        $controlOfficerNames = array_filter(array_map(
            fn (RoleEnum $role): ?string => $role->toPermissionEnum()->keyForId($bookingTypeId),
            RoleEnum::controlOfficerRoles()
        ));

        return array_values(array_diff($permissionNames, $controlOfficerNames));
    }

    public function workflowPermissionNamesFor(Booking $booking): array
    {
        return $this->permissionNamesForBooking($this->workflowPermissionNames(), $booking);
    }

    public function workflowPermissionNames(): array
    {
        if ($this->workflowPermissionNames !== null) {
            return $this->workflowPermissionNames;
        }

        $names = $this->validPermissionNames();

        if ($this->hasRole(RoleEnum::SUPER_ADMIN->toSpatieRoleName())) {
            foreach (BookingType::query()->where('is_outsource', false)->pluck('id') as $bookingTypeId) {
                $names[] = PermissionEnum::ADMIN->keyForId((int) $bookingTypeId);
            }
        }

        return $this->workflowPermissionNames = array_values(array_unique($names));
    }
}
