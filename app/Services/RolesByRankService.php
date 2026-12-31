<?php

namespace App\Services;

use App\Domain\Org\DepartmentRules;
use App\Domain\Org\RankRoleGroups;
use App\Enums\BookingTypeEnum;
use App\Enums\DepartmentEnum;
use App\Enums\RoleEnum;
use App\Models\BookingType;
use App\Models\Department;
use App\Models\Rank;
use App\Models\Unit;
use App\Models\UnitHasBookingType;
use App\Models\User;
use App\Models\VaticanSyncRun;
use App\Support\PermissionRules;
use App\Traits\AuditsPermissionChanges;
use Spatie\Permission\Models\Permission;

class RolesByRankService
{
    use AuditsPermissionChanges;

    private const REASON = 'משיכה מ-Vatican לפי דרגות';

    public function __construct(
        private readonly PermissionRules $rules,
        private readonly AuditService $audit,
    ) {
    }

    public function choices(Unit $unit): array
    {
        $types = $this->bookingTypes($unit);
        $departments = $this->departments($unit);

        return [
            'roles' => array_map(fn (RoleEnum $role): array => [
                'role' => $role->toSpatieRoleName(),
                'label' => self::label($role),
                'needs_department' => RankRoleGroups::needsDepartment($role->toSpatieRoleName()),
            ], RankRoleGroups::ROLES),
            'booking_types' => $types,
            'departments' => $departments,
            'previous' => $this->previous($unit, $types, $departments),
        ];
    }

    public function problems(Unit $unit, array $input): array
    {
        $types = array_column($this->bookingTypes($unit), null, 'id');
        $decided = $this->decidedIds($input, array_keys($types));
        $departmentIds = array_column($this->departments($unit), 'id');
        $rankNames = Rank::query()->pluck('name', 'id')->all() + [RankRoleGroups::NO_RANK => 'ללא דרגה'];
        $problems = [];
        $groupOfRank = [];

        if (array_diff($decided, array_keys($types)) !== []) {
            $problems['booking_type_ids'] = 'אחד התחומים שנשלחו אינו תחום של היחידה.';
        }

        foreach (array_values($input['groups']) as $index => $group) {
            foreach (array_unique(array_map('intval', $group['rank_ids'])) as $rankId) {
                if (!array_key_exists($rankId, $rankNames)) {
                    $problems["groups.{$index}.rank_ids"] = 'אחת הדרגות לא נמצאה. משכו את הדרגות שוב ונסו שנית.';
                } elseif (isset($groupOfRank[$rankId])) {
                    $problems["groups.{$index}.rank_ids"] = "הדרגה {$rankNames[$rankId]} כבר נמצאת בקבוצה אחרת.";
                }

                $groupOfRank[$rankId] = $index;
            }

            $departmentId = $group['department_id'] ?? null;
            $hasOfficer = in_array(true, array_map(fn (array $given): bool => RankRoleGroups::needsDepartment($given['role']), $group['roles']), true);

            if ($hasOfficer && $departmentId === null) {
                $problems["groups.{$index}.department_id"] = 'לרמ"ד תו"ב חייבים לבחור מחלקה.';
            } elseif (!$hasOfficer && $departmentId !== null) {
                $problems["groups.{$index}.department_id"] = 'מחלקה נבחרת רק יחד עם רמ"ד תו"ב.';
            } elseif ($departmentId !== null && !in_array((int) $departmentId, $departmentIds, true)) {
                $problems["groups.{$index}.department_id"] = 'המחלקה שנבחרה אינה מחלקת תו"ב של היחידה.';
            }

            foreach (array_values($group['roles']) as $place => $given) {
                foreach (array_map('intval', $given['booking_type_ids']) as $bookingTypeId) {
                    $path = "groups.{$index}.roles.{$place}.booking_type_ids";

                    if (!isset($types[$bookingTypeId]) || !in_array($bookingTypeId, $decided, true)) {
                        $problems[$path] = 'אחד התחומים שנבחרו אינו תחום של היחידה.';
                    } elseif (!in_array($given['role'], $types[$bookingTypeId]['roles'], true)) {
                        $problems[$path] = self::label(RoleEnum::fromSpatieRole($given['role'])) . " אינו תפקיד בתחום {$types[$bookingTypeId]['display_name']}.";
                    }
                }
            }
        }

        return $problems;
    }

    public function decision(Unit $unit, array $input): array
    {
        return [
            'apply_to' => $input['apply_to'] ?? RankRoleGroups::WHO_ENTERS,
            'booking_type_ids' => $this->decidedIds($input, array_column($this->bookingTypes($unit), 'id')),
            'groups' => array_map(fn (array $group): array => [
                'rank_ids' => $this->ids($group['rank_ids']),
                'department_id' => isset($group['department_id']) ? (int) $group['department_id'] : null,
                'roles' => array_map(fn (array $given): array => [
                    'role' => $given['role'],
                    'booking_type_ids' => $this->ids($given['booking_type_ids']),
                ], array_values($group['roles'])),
            ], array_values($input['groups'])),
        ];
    }

    public function recordDecision(Unit $unit, array $decision, User $actor): void
    {
        $ranks = Rank::query()->pluck('name', 'id')->all() + [RankRoleGroups::NO_RANK => 'ללא דרגה'];
        $types = BookingType::query()->pluck('display_name', 'id')->all();
        $departments = Department::query()->pluck('name', 'id')->all();

        $this->audit->record([
            'action' => 'org.unit.people_by_rank',
            'entity_type' => 'unit',
            'entity_id' => $unit->id,
            'unit_id' => $unit->id,
            'after' => [
                'apply_to' => $decision['apply_to'],
                'groups' => array_map(fn (array $group): array => [
                    'ranks' => array_map(fn (int $id): string => (string) ($ranks[$id] ?? $id), $group['rank_ids']),
                    'department' => $group['department_id'] === null ? null : ($departments[$group['department_id']] ?? null),
                    'roles' => array_map(fn (array $given): array => [
                        'role' => self::label(RoleEnum::fromSpatieRole($given['role'])),
                        'booking_types' => array_map(fn (int $id): string => (string) ($types[$id] ?? $id), $given['booking_type_ids']),
                    ], $group['roles']),
                ], $decision['groups']),
            ],
        ], $actor);
    }

    public function give(User $user, array $group, bool $enters, ?User $startedBy = null): array
    {
        $before = $this->permissionNamesOf($user);

        if ($group['department_id'] !== null && $user->department_id === null) {
            $user->department_id = $group['department_id'];
            $user->save();
        }

        $mayBeOfficer = DepartmentRules::isSharedWithMobile($user->department_id === null ? null : (int) $user->department_id);
        $refused = false;
        $roleOfName = [];

        foreach ($group['roles'] as $given) {
            if (RankRoleGroups::needsDepartment($given['role']) && !$mayBeOfficer) {
                $refused = true;

                continue;
            }

            foreach ($given['booking_type_ids'] as $bookingTypeId) {
                $role = RankRoleGroups::roleOn($given['role'], $bookingTypeId);

                if ($role !== null && $this->rules->hasLink($role->value, $bookingTypeId)) {
                    $roleOfName[$role->toPermissionEnum()->keyForId($bookingTypeId)] = $role;
                }
            }
        }

        $missing = Permission::query()->whereIn('name', array_diff(array_keys($roleOfName), $before))->get();

        if ($missing->isEmpty()) {
            return ['given' => false, 'refused' => $refused];
        }

        $roles = $missing->map(fn (Permission $permission): RoleEnum => $roleOfName[$permission->name])->unique();

        foreach ($roles as $role) {
            if (!$user->hasRole($role->toSpatieRoleName())) {
                $user->assignRole($role->value);
            }
        }

        $user->givePermissionTo($missing);

        if ($enters && $roles->every(fn (RoleEnum $role): bool => $role === RoleEnum::USER)) {
            $user->markRolesChanged();
        } else {
            $this->auditPermissionChange($user, $before, self::REASON, $startedBy);
        }

        return ['given' => true, 'refused' => $refused];
    }

    private function bookingTypes(Unit $unit): array
    {
        $carBookingId = (int) BookingTypeEnum::CAR_BOOKING->getBookingTypeId();

        return BookingType::query()
            ->whereIn('id', BookingTypeEnum::mobileSyncedIds())
            ->whereIn('id', UnitHasBookingType::query()->where('unit_id', $unit->id)->select('booking_type_id'))
            ->orderBy('id')
            ->get(['id', 'display_name'])
            ->map(function (BookingType $type) use ($carBookingId): array {
                $roles = $this->rolesOn((int) $type->id);

                return [
                    'id' => (int) $type->id,
                    'display_name' => $type->display_name,
                    'roles' => $roles,
                    'user_by_default' => (int) $type->id !== $carBookingId && in_array(RoleEnum::USER->toSpatieRoleName(), $roles, true),
                ];
            })
            ->all();
    }

    private function rolesOn(int $bookingTypeId): array
    {
        return array_values(array_filter(RankRoleGroups::names(), function (string $name) use ($bookingTypeId): bool {
            $role = RankRoleGroups::roleOn($name, $bookingTypeId);

            return $role !== null && $this->rules->hasLink($role->value, $bookingTypeId);
        }));
    }

    private function departments(Unit $unit): array
    {
        return Department::query()
            ->where('unit_id', $unit->id)
            ->where('is_active', true)
            ->whereIn('id', array_column(DepartmentEnum::cases(), 'value'))
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn (Department $department): array => ['id' => (int) $department->id, 'name' => $department->name])
            ->all();
    }

    private function previous(Unit $unit, array $types, array $departments): ?array
    {
        $decision = VaticanSyncRun::query()
            ->where('kind', 'users')
            ->where('unit_id', $unit->id)
            ->whereNotNull('role_groups')
            ->latest('id')
            ->first()
            ?->role_groups;

        if ($decision === null) {
            return null;
        }

        $rolesByType = array_column($types, 'roles', 'id');
        $departmentIds = array_column($departments, 'id');
        $rankIds = [RankRoleGroups::NO_RANK, ...Rank::query()->pluck('id')->map(fn ($id): int => (int) $id)->all()];
        $groups = [];

        foreach ($decision['groups'] as $group) {
            $group['rank_ids'] = array_values(array_intersect($group['rank_ids'], $rankIds));
            $group['department_id'] = in_array($group['department_id'], $departmentIds, true) ? $group['department_id'] : null;
            $roles = [];

            foreach ($group['roles'] as $given) {
                $given['booking_type_ids'] = array_values(array_filter(
                    $given['booking_type_ids'],
                    fn (int $id): bool => in_array($given['role'], $rolesByType[$id] ?? [], true),
                ));

                if ($given['booking_type_ids'] !== [] && ($group['department_id'] !== null || !RankRoleGroups::needsDepartment($given['role']))) {
                    $roles[] = $given;
                }
            }

            if ($group['rank_ids'] !== []) {
                $groups[] = ['roles' => $roles] + $group;
            }
        }

        return $groups === [] ? null : [
            'apply_to' => $decision['apply_to'],
            'booking_type_ids' => array_values(array_intersect($decision['booking_type_ids'], array_keys($rolesByType))),
            'groups' => $groups,
        ];
    }

    private static function label(RoleEnum $role): string
    {
        return trim($role->getPermissionDisplayName());
    }

    private function decidedIds(array $input, array $ofTheUnit): array
    {
        return $this->ids($input['booking_type_ids'] ?? $ofTheUnit);
    }

    private function ids(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }
}
