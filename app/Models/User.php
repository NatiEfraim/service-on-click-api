<?php

namespace App\Models;

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Support\IdNumber;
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
    use HasApiTokens, HasFactory, Notifiable, HasRoles, MarksExportedRows;

    protected string $guard_name = "passport";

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
        'is_added_by_hand',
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
        'is_added_by_hand' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (User $user) {
            if (empty($user->uuid)) {
                $user->uuid = (string) Str::uuid();
            }
        });
    }

    protected static function exportFlag(): string
    {
        return 'is_exported_role';
    }

    protected static function exportedFields(): array
    {
        return ['personal_id', 'phone', 'unit_id', 'department_id', 'is_deleted'];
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

    public function scopeListedFor(Builder $query, User $actor): Builder
    {
        return $actor->isSuperAdmin() ? $query : $query->manageableBy($actor);
    }

    public function isManageableBy(User $actor): bool
    {
        return static::query()->whereKey($this->getKey())->manageableBy($actor)->exists();
    }

    public function detailsEditableBy(User $actor): bool
    {
        return $actor->isSuperAdmin() || $this->isManageableBy($actor);
    }

    public function markRolesChanged(): void
    {
        $this->markChanged();
    }

    public function hasUnitFromVatican(): bool
    {
        return !$this->is_added_by_hand && $this->unit?->vatican_id !== null;
    }

    public function markKnownToVatican(): void
    {
        $this->writeStraight(['is_added_by_hand' => false]);
    }

    public static function inactiveWithNumber(string $personalNumber): ?self
    {
        return static::query()->where('personal_number', $personalNumber)->where('is_deleted', true)->first();
    }

    public static function refusalForIdNumber(string $personalId, ?self $person = null): ?string
    {
        if (($refusal = IdNumber::refusal($personalId)) !== null) {
            return $refusal;
        }

        $holder = static::query()
            ->where('personal_id', $personalId)
            ->when($person !== null, fn (Builder $others) => $others->whereKeyNot($person->id), fn (Builder $others) => $others->whereNotNull('personal_number'))
            ->first(['id', 'personal_number']);

        return match (true) {
            $holder === null => null,
            filled($holder->personal_number) => "משתמש עם אותה תעודת זהות כבר קיים במערכת, במספר אישי {$holder->personal_number}",
            default => 'תעודת הזהות כבר שמורה במערכת אצל משתמש אחר',
        };
    }

    public static function markRolesChangedFor(string $column, int $id): int
    {
        return static::markWaiting(static::query()->where($column, $id)->pluck('id')->all());
    }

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

        foreach ([PermissionEnum::BARBER, PermissionEnum::VICE_APPROVER, PermissionEnum::APPROVER, PermissionEnum::ADMIN] as $higherPermission) {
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
