<?php

namespace App\Models;

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Support\PermissionRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Passport\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, HasRoles;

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

        // Whatever a save changes, updated_at only moves on: save() alone would put now() there, which may be behind.
        static::updating(function (User $user) {
            $user->updated_at = $user->nextVersion();
        });

        // A field the users file carries changed: the person goes out again in the next users file, as after a change of
        // their roles. After the save and not in it: save() writes only what differs from the model, and an export may
        // have marked the person as sent since the model was loaded.
        static::updated(function (User $user) {
            if ($user->wasChanged(['personal_id', 'phone', 'unit_id', 'department_id'])) {
                $user->markRolesChanged();
            }
        });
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
     * Roles this user may neither see nor change on somebody else. Nobody reaches a super admin through the API; the
     * three system commanders are invisible to each other, since only the super admin appoints a commander; and the
     * ביטחון מידע officer answers to the ביטחון מידע commander alone, who needs to appoint and remove them.
     */
    public function unmanageableRoleNames(): array
    {
        $names = [RoleEnum::SUPER_ADMIN->toSpatieRoleName()];

        if ($this->hasRole(RoleEnum::SUPER_ADMIN->toSpatieRoleName())) {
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

    public function scopeManageableBy(Builder $query, User $actor): Builder
    {
        return $query->whereDoesntHave('roles', fn (Builder $roles) => $roles->whereIn('name', $actor->unmanageableRoleNames()));
    }

    public function isManageableBy(User $actor): bool
    {
        return !$this->hasAnyRole($actor->unmanageableRoleNames());
    }

    /**
     * The person goes out in the next users file, with everything they hold by then. Written straight to the row: an export
     * may have marked them as sent after this model was loaded, and save() would skip a flag the model still has at 0.
     */
    public function markRolesChanged(): void
    {
        $version = $this->nextVersion();

        static::query()->whereKey($this->getKey())->toBase()->update(['is_exported_role' => false, 'updated_at' => $version]);
        $this->forceFill(['is_exported_role' => false, 'updated_at' => $version])->syncOriginalAttributes(['is_exported_role', 'updated_at']);
    }

    /**
     * The person's next updated_at. It is the version markRolesExported() compares, so every change moves it on and none
     * takes it back: by one second when the last change fell in this same second, and then it is ahead of the clock. A
     * run that read the person before the change leaves them waiting.
     */
    private function nextVersion(): Carbon
    {
        $last = static::query()->whereKey($this->getKey())->toBase()->lockForUpdate()->value('updated_at');

        return $last === null ? now() : now()->max(Carbon::parse($last)->addSecond());
    }

    /**
     * markRolesChanged() for everybody of one unit or one department at once: the users file carries the unit's and
     * the department's application id, so when one of those changes, each of its people has a new value to send.
     * updated_at moves with the flag - it is the version markRolesExported() compares, so a run that is reading these
     * people right now leaves them waiting.
     */
    public static function markRolesChangedFor(string $column, int $id): int
    {
        return static::query()->where($column, $id)->toBase()->update(['is_exported_role' => false, 'updated_at' => now()]);
    }

    public static function markRolesExported(array $versions): int
    {
        $idsByVersion = [];

        foreach ($versions as $id => $updatedAt) {
            $idsByVersion[(string) $updatedAt][] = $id;
        }

        $marked = 0;

        foreach ($idsByVersion as $updatedAt => $ids) {
            foreach (array_chunk($ids, 2000) as $chunk) {
                $marked += static::query()
                    ->whereIn('id', $chunk)
                    ->where('is_exported_role', false)
                    ->when(
                        (string) $updatedAt === '',
                        fn (Builder $query) => $query->whereNull('updated_at'),
                        fn (Builder $query) => $query->where('updated_at', $updatedAt),
                    )
                    ->toBase()
                    ->update(['is_exported_role' => true]);
            }
        }

        return $marked;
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
