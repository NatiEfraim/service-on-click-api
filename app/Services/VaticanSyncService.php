<?php

namespace App\Services;

use App\Domain\Org\RankRoleGroups;
use App\Enums\BookingTypeEnum;
use App\Enums\HttpStatusCodeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Enums\StatusBookingEnum;
use App\Models\Booking;
use App\Models\Rank;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Spatie\Permission\Models\Permission;

class VaticanSyncService
{
    private array $changes = [];

    private ?Permission $carBookingPermission = null;

    private array $carBookingUnits = [];

    public function changes(): array
    {
        return $this->changes;
    }

    public function __construct(
        private readonly VaticanService $vatican,
        private readonly UserService $users,
        private readonly OpenBookingCancellationService $openBookings,
        private readonly AuditService $audit,
        private readonly RolesByRankService $rolesByRank,
    ) {
    }

    public const SLICES = 10;

    public const SLICE_MAX_ROWS = 200;

    public const USERS_SLICE_ROWS = 300;

    public const ASKED_SLICE_ROWS = 50;

    public const PREVIEW_ASKS_SECONDS = 15;

    private const STAYS = 'stays';

    private const LEAVES = 'leaves';

    private const LEAVES_UNSENT_UNIT = 'leaves_unsent_unit';

    private const ADDED_BY_HAND = 'added_by_hand';

    public function syncUnits(): array
    {
        return $this->inOneGo('units');
    }

    public function syncRanks(): array
    {
        return $this->inOneGo('ranks');
    }

    public function syncUsers(?Unit $target = null): array
    {
        return $this->inOneGo('users', $target);
    }

    private function inOneGo(string $kind, ?Unit $target = null): array
    {
        $plan = $this->prepare($kind, $target);

        if (!$plan['ok']) {
            return $plan;
        }

        $run = function () use ($kind, $plan, $target): array {
            $counts = $plan['counts'];
            $this->begin($kind, $plan['rows'], $counts);

            foreach ($this->slices($kind, $plan['rows']) as $part) {
                $this->applySlice($kind, $part, $counts, $plan['unit']);
            }

            if ($kind === 'users') {
                $after = 0;

                while (($ids = $this->goneIds($plan['unit'], $plan['rows'], $after)) !== []) {
                    $this->retireSlice($ids, $counts, $plan['unit']);
                    $after = max($ids);
                }
            }

            if ($kind === 'users' && $target === null) {
                for ($from = []; $from !== null; $from = $part['next']) {
                    $part = $this->othersToAsk($plan['unit'], $from);
                    $this->retireSlice($part['ids'], $counts, $part['unit']);
                }
            }

            return $this->finish($kind, $plan['rows'], $counts, $plan['unit']);
        };

        return $kind === 'users' ? $run() : DB::transaction($run);
    }

    public function slices(string $kind, array $rows): array
    {
        $size = $kind === 'users'
            ? self::USERS_SLICE_ROWS
            : max(1, min(self::SLICE_MAX_ROWS, (int) ceil(count($rows) / self::SLICES)));

        return array_chunk($rows, $size);
    }

    public function prepare(string $kind, ?Unit $target = null): array
    {
        return match ($kind) {
            'units' => $this->prepareUnits(),
            'ranks' => $this->prepareRanks(),
            'users' => $this->prepareUsers($target),
        };
    }

    public function begin(string $kind, array $rows, array &$counts): void
    {
        if ($kind === 'units') {
            $counts['linked'] = DB::transaction(fn (): int => $this->linkExistingUnits($rows));
        }
    }

    public function applySlice(string $kind, array $rows, array &$counts, ?Unit $unit = null, ?RankRoleGroups $groups = null, ?User $startedBy = null): void
    {
        match ($kind) {
            'units' => $this->saveUnits($rows, $counts),
            'ranks' => $this->saveRanks($rows, $counts),
            'users' => $this->savePeople($rows, $counts, $unit, $groups, $startedBy),
        };
    }

    public function finish(string $kind, array $rows, array &$counts, ?Unit $unit = null): array
    {
        if ($kind === 'units') {
            $counts['deactivated'] = Unit::withVatican()
                ->whereNotNull('vatican_id')
                ->where('is_active', true)
                ->whereNotIn('vatican_id', array_values(array_unique(array_column($rows, 'vatican_id'))))
                ->toBase()
                ->update(['is_active' => false, 'updated_at' => now()]);

            return ['ok' => true, 'message' => 'Vatican units synced.', 'counts' => $counts];
        }

        if ($kind === 'ranks') {
            $counts['deactivated'] = Rank::query()
                ->where('is_active', true)
                ->whereNotIn('vatican_id', array_column($rows, 'vatican_id'))
                ->toBase()
                ->update(['is_active' => false, 'is_exported' => false, 'updated_at' => now()]);

            return ['ok' => true, 'message' => 'Vatican ranks synced.', 'counts' => $counts];
        }

        return ['ok' => true, 'message' => "The people of {$unit->vatican_name} synced into unit {$unit->name}.", 'counts' => $counts];
    }

    private function prepareUnits(): array
    {
        $units = $this->vatican->units();

        if ($units instanceof HttpStatusCodeEnum) {
            return $this->failed('Vatican did not return the units (' . $units->name . '); nothing was changed.');
        }

        if ($units === []) {
            return $this->failed('Vatican returned no units; nothing was changed.');
        }

        return ['ok' => true, 'message' => '', 'counts' => ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'deactivated' => 0, 'linked' => 0], 'rows' => array_values($units), 'unit' => null];
    }

    private function saveUnits(array $rows, array &$counts): void
    {
        $now = now();

        foreach ($rows as $row) {
            $unit = Unit::withVatican()->where('vatican_id', $row['vatican_id'])->first();

            if ($unit === null) {
                $unit = new Unit(['name' => '', 'vatican_id' => $row['vatican_id'], 'in_system' => false, 'is_exported' => true, 'is_deleted' => false]);
            }

            $unit->fill(['vatican_name' => $row['name'], 'is_active' => true]);
            $key = !$unit->exists ? 'created' : ($unit->isDirty() ? 'updated' : 'unchanged');
            $unit->synced_at = $now;
            $unit->save();
            $counts[$key]++;
        }
    }

    private function prepareRanks(): array
    {
        $ranks = $this->vatican->ranks();

        if ($ranks instanceof HttpStatusCodeEnum) {
            return $this->failed('Vatican did not return the ranks (' . $ranks->name . '); nothing was changed.');
        }

        if ($ranks === []) {
            return $this->failed('Vatican returned no ranks; nothing was changed.');
        }

        return ['ok' => true, 'message' => '', 'counts' => ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'deactivated' => 0], 'rows' => array_values($ranks), 'unit' => null];
    }

    private function saveRanks(array $rows, array &$counts): void
    {
        $now = now();
        $existing = Rank::query()->get()->keyBy('vatican_id');

        foreach ($rows as $row) {
            $rank = $existing[$row['vatican_id']] ?? new Rank(['vatican_id' => $row['vatican_id'], 'is_exported' => false]);
            $rank->fill(['name' => $row['name'], 'sap_id' => $row['sap_id'], 'is_active' => true]);
            $key = !$rank->exists ? 'created' : ($rank->isDirty() ? 'updated' : 'unchanged');
            $rank->synced_at = $now;
            $rank->save();
            $counts[$key]++;
        }
    }

    public function targetRefusal(Unit $target): ?array
    {
        if ($target->vatican_id === null) {
            return $this->failed("Unit {$target->id} is not linked to a Vatican unit: run vatican:sync-units first.") + ['guard' => true];
        }

        if (!$target->isActivated() || !$target->is_active) {
            return $this->failed("The Vatican unit \"{$target->vatican_name}\" ({$target->vatican_id}) is not an active unit of this system.") + ['guard' => true];
        }

        if (!$target->isSent()) {
            return $this->failed("היחידה {$target->vatican_name} עוד לא נשלחה לאפליקציה, ולכן אי אפשר למשוך את המשתמשים שלה. אפשר יהיה אחרי השליחה הבאה, בדרך כלל תוך 15 דקות.") + ['guard' => true];
        }

        return null;
    }

    private function prepareUsers(?Unit $target): array
    {
        if ($target !== null && ($refusal = $this->targetRefusal($target)) !== null) {
            return $refusal;
        }

        $unit = $target ?? $this->hatalVaticanUnit();

        if ($unit === null) {
            return $this->failed('No Vatican unit named "' . $this->hatalName() . '" in units: run vatican:sync-units first, or check VATICAN_HATAL_UNIT_NAME.');
        }

        if (!$unit->isActivated()) {
            return $this->failed("The Vatican unit \"{$unit->vatican_name}\" ({$unit->vatican_id}) is not a unit of this system: create it from the Vatican list on the organization screen.");
        }

        $vaticanName = (string) $unit->vatican_name;
        $people = $this->vatican->unitUsers((string) $unit->vatican_id);

        if ($people instanceof HttpStatusCodeEnum) {
            return $this->failed('Vatican did not return the people of ' . $vaticanName . ' (' . $people->name . '); nothing was changed.');
        }

        if ($people === []) {
            return $this->failed('Vatican returned nobody for ' . $vaticanName . '; nothing was changed.');
        }

        $this->changes = [];
        $rows = $this->onceEach($people);

        return ['ok' => true, 'message' => '', 'counts' => ['created' => 0, 'updated' => 0, 'restored' => 0, 'moved' => 0, 'unchanged' => 0, 'skipped' => 0, 'deleted' => 0, 'canceled_bookings' => 0, 'car_booking_granted' => 0, 'unknown_rank' => 0, 'merged' => count($people) - count($rows)], 'rows' => $rows, 'unit' => $unit];
    }

    private function onceEach(array $people): array
    {
        $rows = [];
        $placeOf = [];

        foreach ($people as $person) {
            $keys = [];
            $place = null;

            foreach (['personal_number', 'personal_id'] as $column) {
                if (!blank($person[$column] ?? null)) {
                    $keys[] = $key = "{$column}:{$person[$column]}";
                    $place ??= $placeOf[$key] ?? null;
                }
            }

            $place ??= count($rows);
            $rows[$place] = isset($rows[$place]) ? $this->oneOf($rows[$place], $person) : $person;

            foreach ($keys as $key) {
                $placeOf[$key] = $place;
            }
        }

        return $rows;
    }

    private function oneOf(array $first, array $second): array
    {
        [$kept, $other] = Rank::isLeading($first['rank']) && !Rank::isLeading($second['rank']) ? [$first, $second] : [$second, $first];

        foreach ($other as $column => $value) {
            $kept[$column] ??= $value;
        }

        return $kept;
    }

    private function savePeople(array $people, array &$counts, Unit $unit, ?RankRoleGroups $groups = null, ?User $startedBy = null): void
    {
        $ranks = Rank::query()->get()->keyBy('vatican_id');
        $unknownRanks = [];

        foreach ($people as $person) {
            if (preg_match(PersonLookupService::PERSONAL_NUMBER_REGEX, (string) $person['personal_number']) !== 1) {
                $counts['skipped']++;
                $this->changes[] = ['action' => 'skipped', 'id' => null, 'before' => null, 'after' => ['personal_number' => $person['personal_number'], 'full_name' => $person['full_name']]];
                continue;
            }

            $rank = $this->rankOf($person['rank'], $ranks);

            if ($person['rank'] !== null && $rank === null) {
                $counts['unknown_rank']++;
                $unknownRanks[$person['rank']['vatican_id'] ?? $person['rank']['name']] = trim("{$person['rank']['vatican_id']} {$person['rank']['name']}");
            }

            try {
                [$action, $carBooking, $canceled, $byRank] = DB::transaction(fn (): array => $this->upsertPerson($person, $unit, $rank, $groups, $startedBy));
                $counts[$action]++;
                $counts['car_booking_granted'] += $carBooking ? 1 : 0;
                $counts['canceled_bookings'] += $canceled;

                if ($groups !== null) {
                    $counts['roles_given'] = ($counts['roles_given'] ?? 0) + ($byRank['given'] ? 1 : 0);
                    $counts['roles_refused'] = ($counts['roles_refused'] ?? 0) + ($byRank['refused'] ? 1 : 0);
                }
            } catch (\Throwable $e) {
                Log::error("vatican:sync-users: person {$person['personal_number']} was not saved: " . $e->getMessage());
                $counts['skipped']++;
                $this->changes[] = ['action' => 'skipped', 'id' => null, 'before' => null, 'after' => ['personal_number' => $person['personal_number'], 'full_name' => $person['full_name'], 'error' => $e->getMessage()]];
            }
        }

        if ($unknownRanks !== []) {
            Log::warning('vatican:sync-users: Vatican gave ranks that are not in the ranks table (' . implode(', ', $unknownRanks) . '), so their people kept the rank they had: run vatican:sync-ranks.');
        }
    }

    private function rankOf(?array $given, Collection $ranks): ?Rank
    {
        if ($given === null) {
            return null;
        }

        return $given['vatican_id'] !== null ? ($ranks[$given['vatican_id']] ?? null) : $ranks->firstWhere('name', $given['name']);
    }

    private function linkExistingUnits(array $vaticanUnits): int
    {
        $linked = 0;
        $taken = Unit::query()->whereNotNull('vatican_id')->pluck('vatican_id')->flip()->all();
        $byName = collect($vaticanUnits)->groupBy(fn (array $row): string => $this->normalizeName($row['name']));

        foreach (Unit::query()->whereNull('vatican_id')->where('is_deleted', false)->get() as $unit) {
            $matches = $byName[$this->normalizeName((string) $unit->displayName())] ?? collect();

            if ($matches->count() !== 1 || isset($taken[$matches->first()['vatican_id']])) {
                continue;
            }

            $vaticanId = $matches->first()['vatican_id'];
            Unit::withVatican()->where('in_system', false)->where('vatican_id', $vaticanId)->toBase()->delete();

            $unit->vatican_id = $vaticanId;
            $unit->save();
            $taken[$vaticanId] = true;
            $linked++;
        }

        return $linked;
    }

    private function upsertPerson(array $person, Unit $unit, ?Rank $rank, ?RankRoleGroups $groups, ?User $startedBy): array
    {
        $user = User::query()->where('personal_number', $person['personal_number'])->first()
            ?? ($person['personal_id'] !== null ? User::query()->where('personal_id', $person['personal_id'])->first() : null);
        $byRank = ['given' => false, 'refused' => false];

        if ($user === null) {
            $group = $groups?->groupOf($rank?->id);
            $user = User::create([
                'personal_number' => $person['personal_number'],
                'personal_id' => $this->freeOrNull('personal_id', $person['personal_id'], null),
                'full_name' => $person['full_name'],
                'phone' => $person['phone'],
                'unit_id' => $unit->id,
                'rank_id' => $rank?->id,
                'is_rank_from_vatican' => $rank !== null,
                'is_deleted' => false,
            ]);
            $user->assignRole(RoleEnum::USER->value);
            $this->users->grantRequesterPermissions($user, $this->notByDefault($groups, $group));
            $byRank = $group === null ? $byRank : $this->rolesByRank->give($user, $group, enters: true, startedBy: $startedBy);
            $carBooking = $this->grantCarBookingByRank($user, $rank);
            $this->record('created', $user, null);

            return ['created', $carBooking, 0, $byRank];
        }

        $before = $this->snapshot($user);

        if ($this->staysWithItsLeadingRank($user, $person['rank'], $unit)) {
            $this->record('unchanged', $user, $before);

            return ['unchanged', false, 0, $byRank];
        }
        $wasDeleted = (bool) $user->is_deleted;

        foreach (['full_name', 'phone'] as $column) {
            if (!blank($person[$column])) {
                $user->{$column} = $person[$column];
            }
        }

        foreach (['personal_number', 'personal_id'] as $column) {
            if (!blank($person[$column]) && ($free = $this->freeOrNull($column, $person[$column], $user->id)) !== null) {
                $user->{$column} = $free;
            }
        }

        if ($rank !== null) {
            $user->rank_id = $rank->id;
            $user->is_rank_from_vatican = true;
        }

        $user->is_deleted = false;
        $user->is_added_by_hand = false;

        $fromUnitId = $user->unit_id === null ? null : (int) $user->unit_id;
        $fromDepartmentId = $user->department_id === null ? null : (int) $user->department_id;
        $moved = $fromUnitId !== null && $fromUnitId !== (int) $unit->id;

        if ($fromUnitId !== (int) $unit->id) {
            $user->unit_id = $unit->id;
            $user->department_id = null;
        }

        $dirty = $user->isDirty();
        $user->save();

        $rankNow = $rank ?? $user->rank()->first();
        $group = $user->isSuperAdmin() ? null : $groups?->groupOf($rankNow?->id);
        $enters = $fromUnitId !== (int) $unit->id || $user->roles()->doesntExist();

        $canceled = $this->settleIn($user, $unit, $fromUnitId, $fromDepartmentId, $this->notByDefault($groups, $group));

        if ($group !== null && ($enters || $groups->reachesEverybody())) {
            $byRank = $this->rolesByRank->give($user, $group, $enters, $startedBy);
        }

        $carBooking = $this->grantCarBookingByRank($user, $rankNow);

        if ($wasDeleted) {
            $user->markRolesChanged();
            $this->record('restored', $user, $before);

            return ['restored', $carBooking, $canceled, $byRank];
        }

        $action = $moved ? 'moved' : ($dirty || $carBooking || $byRank['given'] ? 'updated' : 'unchanged');
        $this->record($action, $user, $before);

        return [$action, $carBooking, $canceled, $byRank];
    }

    private function notByDefault(?RankRoleGroups $groups, ?array $group): array
    {
        return [BookingTypeEnum::CAR_BOOKING, ...($group === null ? [] : $groups->decidedBookingTypeIds())];
    }

    private function staysWithItsLeadingRank(User $user, ?array $listedRank, Unit $unit): bool
    {
        if ($user->is_deleted || $user->unit_id === null || (int) $user->unit_id === (int) $unit->id || Rank::isLeading($listedRank)) {
            return false;
        }

        if ((string) $user->rank?->vatican_id !== Rank::LEADING_VATICAN_ID) {
            return false;
        }

        $next = $this->whereToNext($user, $unit);

        if ($next === null) {
            throw new RuntimeException('Vatican could not say in which unit this person has the leading rank; left as is until the next run.');
        }

        return $next instanceof Unit && (int) $next->id === (int) $user->unit_id;
    }

    private function settleIn(User $user, Unit $unit, ?int $fromUnitId, ?int $fromDepartmentId, array $notByDefault = [BookingTypeEnum::CAR_BOOKING]): int
    {
        $moved = $fromUnitId !== null && $fromUnitId !== (int) $unit->id;
        $canceled = $moved ? $this->openBookings->cancelOfWhoMoved($user, $unit) : [];

        if ($user->isSuperAdmin()) {
            return count($canceled);
        }

        if ($moved) {
            $this->resetToPlainUser($user, $unit, $fromUnitId, $fromDepartmentId, $canceled, $notByDefault);
        } elseif ($user->roles()->doesntExist()) {
            $this->users->ensureUserRole($user, $notByDefault);
        } elseif ($fromUnitId === null && $user->hasRole(RoleEnum::USER->toSpatieRoleName())) {
            $this->users->grantRequesterPermissions($user, $notByDefault);
        }

        return count($canceled);
    }

    private function resetToPlainUser(User $user, Unit $unit, int $fromUnitId, ?int $fromDepartmentId, array $canceled, array $notByDefault): void
    {
        $roles = $user->getRoleNames()->sort()->values()->all();
        $permissions = $user->getDirectPermissions()->pluck('name')->sort()->values()->all();
        $released = $this->releaseHandledBookings($user);

        $user->syncPermissions([]);
        $user->syncRoles([RoleEnum::USER->value]);
        $granted = $this->users->grantRequesterPermissions($user, $notByDefault);
        $user->markRolesChanged();

        $this->audit->record([
            'action' => 'user.move',
            'entity_type' => 'user',
            'entity_id' => $user->actorId(),
            'unit_id' => $unit->id,
            'source' => 'automation',
            'before' => ['unit_id' => $fromUnitId, 'department_id' => $fromDepartmentId, 'roles' => $roles, 'permissions' => $permissions],
            'after' => ['unit_id' => (int) $unit->id, 'department_id' => null, 'roles' => [RoleEnum::USER->toSpatieRoleName()], 'permissions' => $granted, 'canceled_bookings' => $canceled, 'released_bookings' => $released],
            'reason' => "מופיע ב-Vatican ביחידה {$unit->vatican_name}",
        ]);
    }

    private function grantCarBookingByRank(User $user, ?Rank $rank): bool
    {
        if ($rank === null || !$rank->grantsCarBooking() || $user->hasRole(RoleEnum::SUPER_ADMIN->toSpatieRoleName()) || !$this->hasCarBooking($user->unit_id)) {
            return false;
        }

        $permission = $this->carBookingPermission();

        if ($permission === null) {
            return false;
        }

        $granted = false;

        if (!$user->hasRole(RoleEnum::USER->toSpatieRoleName())) {
            $user->assignRole(RoleEnum::USER->value);
            $granted = true;
        }

        if (!$user->hasDirectPermission($permission)) {
            $user->givePermissionTo($permission);
            $granted = true;
        }

        if ($granted) {
            $user->markRolesChanged();
        }

        return $granted;
    }

    private function hasCarBooking(?int $unitId): bool
    {
        return $this->carBookingUnits[(int) $unitId] ??= in_array(
            (int) BookingTypeEnum::CAR_BOOKING->getBookingTypeId(),
            $this->users->requesterBookingTypeIdsOfUnit($unitId),
            true,
        );
    }

    private function carBookingPermission(): ?Permission
    {
        if ($this->carBookingPermission === null) {
            $name = (string) PermissionEnum::USER->keyForBooking(BookingTypeEnum::CAR_BOOKING);
            $this->carBookingPermission = Permission::query()->where('name', $name)->first();

            if ($this->carBookingPermission === null) {
                Log::error("vatican:sync-users: the permission {$name} does not exist (run ProdSeeder), so no rank gave car booking.");
            }
        }

        return $this->carBookingPermission;
    }

    private function record(string $action, User $user, ?array $before): void
    {
        $this->changes[] = ['action' => $action, 'id' => (int) $user->id, 'before' => $before, 'after' => $this->snapshot($user->fresh() ?? $user)];
    }

    private function snapshot(User $user): array
    {
        return [
            'personal_number' => $user->personal_number,
            'personal_id' => $user->personal_id,
            'full_name' => $user->full_name,
            'phone' => $user->phone,
            'rank' => $user->rank()->value('name'),
            'unit_id' => $user->unit_id === null ? null : (int) $user->unit_id,
            'department_id' => $user->department_id === null ? null : (int) $user->department_id,
            'is_deleted' => (bool) $user->is_deleted,
            'roles' => $user->roles()->pluck('name')->sort()->implode(', '),
            'car_booking' => $user->permissions()->where('name', (string) PermissionEnum::USER->keyForBooking(BookingTypeEnum::CAR_BOOKING))->exists(),
            'bookings' => $user->exists ? DB::table('bookings')->where('user_id', $user->id)->count() : 0,
            'open_bookings' => $user->exists ? $this->openBookings->openOf([(int) $user->id])->count() : 0,
        ];
    }

    public function goneIds(Unit $unit, array $rows, int $after = 0, int $limit = self::ASKED_SLICE_ROWS): array
    {
        return $this->idsAfter($this->goneQuery($unit, $rows), $after, $limit);
    }

    private function idsAfter(Builder $people, int $after, int $limit = self::ASKED_SLICE_ROWS): array
    {
        return $people->where('id', '>', $after)->orderBy('id')->limit($limit)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    public function othersToAsk(Unit $synced, array $from = []): array
    {
        $active = User::query()->where('is_deleted', false);
        $after = $from['after'] ?? 0;

        $unit = ($from['unplaced'] ?? false) ? null : Unit::query()->activated()
            ->whereNotNull('vatican_id')
            ->whereKeyNot($synced->id)
            ->where('id', '>=', $from['unit'] ?? 0)
            ->whereIn('id', (clone $active)->whereNotNull('unit_id')->select('unit_id'))
            ->orderBy('id')
            ->first();

        if ($unit === null) {
            $ids = $this->idsAfter(
                $active->where(fn (Builder $query) => $query->whereNull('unit_id')->orWhereNotIn('unit_id', Unit::query()->activated()->select('id'))),
                $after,
            );

            return ['unit' => null, 'ids' => $ids, 'next' => count($ids) < self::ASKED_SLICE_ROWS ? null : ['unplaced' => true, 'after' => max($ids)]];
        }

        $nextUnit = ['unit' => (int) $unit->id + 1];
        $people = $this->vatican->unitUsers((string) $unit->vatican_id);

        if ($people instanceof HttpStatusCodeEnum && $people !== HttpStatusCodeEnum::NOT_FOUND) {
            Log::warning("vatican:sync-users: Vatican did not return the people of {$unit->vatican_name} ({$people->name}); they were not checked.");

            return ['unit' => $unit, 'ids' => [], 'next' => $nextUnit];
        }

        $gone = is_array($people) && $people !== [] ? $this->goneQuery($unit, $people) : $this->goneQuery($unit, [])->whereNotNull('personal_number');
        $ids = $this->idsAfter($gone, $after);

        return ['unit' => $unit, 'ids' => $ids, 'next' => count($ids) < self::ASKED_SLICE_ROWS ? $nextUnit : ['unit' => (int) $unit->id, 'after' => max($ids)]];
    }

    public function retireSlice(array $userIds, array &$counts, ?Unit $unit): void
    {
        foreach (User::query()->whereIn('id', $userIds)->where('is_deleted', false)->orderBy('id')->get() as $user) {
            try {
                $next = $this->whereToNext($user, $unit);

                if ($next === null) {
                    Log::warning("vatican:sync-users: Vatican could not say where user {$user->id} ({$user->personal_number}) is now; left as is until the next run.");
                    $counts['skipped']++;

                    continue;
                }

                if ($next === self::ADDED_BY_HAND) {
                    $counts['unchanged']++;

                    continue;
                }

                $wasAddedByHand = $user->is_added_by_hand;

                if ($wasAddedByHand) {
                    $user->markKnownToVatican();
                }

                if ($next === self::STAYS) {
                    if (!$wasAddedByHand) {
                        Log::warning("vatican:sync-users: user {$user->id} ({$user->personal_number}) is missing from the list of {$unit?->vatican_name}, but Vatican still places them there; left as is.");
                    }

                    $counts['unchanged']++;

                    continue;
                }

                if ($next instanceof Unit) {
                    [$carBooking, $canceled] = DB::transaction(fn (): array => $this->moveAway($user, $next));
                    $counts['moved']++;
                    $counts['car_booking_granted'] += $carBooking ? 1 : 0;
                    $counts['canceled_bookings'] += $canceled;

                    continue;
                }

                $canceled = DB::transaction(fn (): int => $this->retire($user, $unit));
                $counts['deleted']++;
                $counts['canceled_bookings'] += $canceled;
            } catch (\Throwable $e) {
                Log::error("vatican:sync-users: user {$user->id} ({$user->personal_number}) was not marked inactive or moved: " . $e->getMessage());
                $counts['skipped']++;
                $this->changes[] = ['action' => 'skipped', 'id' => (int) $user->id, 'before' => null, 'after' => ['personal_number' => $user->personal_number, 'full_name' => $user->full_name, 'error' => $e->getMessage()]];
            }
        }
    }

    public function whereToNext(User $user, ?Unit $from): Unit|string|null
    {
        if (blank($user->personal_number)) {
            return self::LEAVES;
        }

        $person = $this->vatican->person((string) $user->personal_number);

        if ($person === HttpStatusCodeEnum::NOT_FOUND) {
            return $user->is_added_by_hand ? self::ADDED_BY_HAND : self::LEAVES;
        }

        if ($person instanceof HttpStatusCodeEnum) {
            return null;
        }

        $vaticanId = $person['unit_vatican_id'] ?? null;
        $target = Unit::ofVatican($vaticanId, $person['unit'] ?? null);

        if ($target === null && blank($vaticanId) && !blank($person['unit'] ?? null)) {
            return null;
        }

        if ($target === null || !$target->isActivated()) {
            return self::LEAVES;
        }

        if ($from !== null && (int) $target->id === (int) $from->id) {
            return self::STAYS;
        }

        return $target->isSent() ? $target : self::LEAVES_UNSENT_UNIT;
    }

    private function moveAway(User $user, Unit $to): array
    {
        $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
        $before = $this->snapshot($user);
        $fromUnitId = $user->unit_id === null ? null : (int) $user->unit_id;
        $fromDepartmentId = $user->department_id === null ? null : (int) $user->department_id;

        $user->unit_id = $to->id;
        $user->department_id = null;
        $user->save();

        $canceled = $this->settleIn($user, $to, $fromUnitId, $fromDepartmentId);
        $carBooking = $this->grantCarBookingByRank($user, $user->rank()->first());

        Log::info("vatican:sync-users: user {$user->id} ({$user->personal_number}) is in Vatican unit {$to->vatican_name} now: moved there" . ($user->isSuperAdmin() ? ', still a super admin.' : ' as a plain user.') . " {$canceled} open bookings canceled.");
        $this->record('moved', $user, $before);

        return [$carBooking, $canceled];
    }

    private function retire(User $user, ?Unit $unit): int
    {
        $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
        $before = $this->snapshot($user);
        $roles = $user->getRoleNames()->sort()->values()->all();
        $permissions = $user->getDirectPermissions()->pluck('name')->sort()->values()->all();
        $where = $unit === null ? 'ביחידה שהוגדרה במערכת' : "ביחידה {$unit->vatican_name}";

        $canceled = $this->openBookings->cancelOfWhoLeft($user, "המבקש אינו מופיע ב-Vatican {$where}");
        $released = $this->releaseHandledBookings($user);

        $user->syncPermissions([]);
        $user->syncRoles([]);
        $user->tokens()->delete();
        $user->is_deleted = true;
        $user->save();

        if (!$user->in_app) {
            User::query()->whereKey($user->id)->toBase()->update(['is_exported_role' => true]);
        }

        $this->audit->record([
            'action' => 'user.retire',
            'entity_type' => 'user',
            'entity_id' => $user->actorId(),
            'unit_id' => $user->unit_id,
            'source' => 'automation',
            'before' => ['is_deleted' => false, 'roles' => $roles, 'permissions' => $permissions],
            'after' => ['is_deleted' => true, 'roles' => [], 'permissions' => [], 'canceled_bookings' => $canceled, 'released_bookings' => $released],
            'reason' => "לא מופיע ב-Vatican {$where}",
        ]);

        Log::info("vatican:sync-users: user {$user->id} ({$user->personal_number}) is in no unit the application has: marked inactive, roles and permissions taken, " . count($canceled) . ' open bookings canceled.');
        $this->changes[] = ['action' => 'deleted', 'id' => (int) $user->id, 'before' => $before, 'after' => $this->snapshot($user->fresh() ?? $user)];

        return count($canceled);
    }

    private function releaseHandledBookings(User $user): array
    {
        $serials = [];

        $handled = Booking::query()
            ->where('handler_user_id', $user->id)
            ->whereNotIn('status_id', StatusBookingEnum::terminalIds())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($handled as $booking) {
            $booking->forceFill(['handler_user_id' => null, 'handler_assigned_at' => null, 'version' => (int) $booking->version + 1])->save();
            $serials[] = $booking->serial_number === null ? (int) $booking->id : (int) $booking->serial_number;
        }

        return $serials;
    }

    public function previewUsers(?Unit $target = null): array
    {
        $plan = $this->prepare('users', $target);

        if (!$plan['ok']) {
            return $plan;
        }

        $unit = $plan['unit'];
        [$numbers, $ids] = $this->listed($plan['rows']);
        $valid = array_values(array_filter(
            $plan['rows'],
            fn (array $person): bool => preg_match(PersonLookupService::PERSONAL_NUMBER_REGEX, (string) $person['personal_number']) === 1,
        ));
        $knownNumbers = User::query()->whereIn('personal_number', $numbers)->pluck('personal_number')->map(fn ($n): string => (string) $n)->flip();
        $knownIds = User::query()->whereIn('personal_id', $ids)->pluck('personal_id')->map(fn ($n): string => (string) $n)->flip();
        $existing = count(array_filter($valid, fn (array $person): bool => isset($knownNumbers[(string) $person['personal_number']])
            || ($person['personal_id'] !== null && isset($knownIds[(string) $person['personal_id']]))));
        $listed = $this->withTheirUsers($valid);
        $stopAsking = now()->addSeconds(self::PREVIEW_ASKS_SECONDS);
        $staying = [];

        foreach ($listed as ['person' => $person, 'user' => $user]) {
            if ($user !== null && now()->lessThan($stopAsking) && $this->staysOnPreview($user, $person['rank'], $unit)) {
                $staying[] = (int) $user->id;
            }
        }

        $moved = User::query()
            ->where(fn (Builder $query) => $query->whereIn('personal_number', $numbers)->orWhereIn('personal_id', $ids))
            ->whereNotNull('unit_id')
            ->where('unit_id', '!=', $unit->id)
            ->whereNotIn('id', $staying)
            ->pluck('id')
            ->all();
        $canceled = $this->openBookings->openOf($moved)->count();

        $parts = [['unit' => $unit, 'ids' => $this->goneQuery($unit, $plan['rows'])->pluck('id')->all()]];

        if ($target === null) {
            for ($from = []; $from !== null; $from = $part['next']) {
                $parts[] = $part = $this->othersToAsk($unit, $from);
            }
        }

        $retired = [];
        $asked = ['moved_away' => 0, 'unit_not_sent' => 0, 'unanswered' => 0, 'unchecked' => 0];

        foreach ($parts as $part) {
            foreach (User::query()->whereIn('id', $part['ids'])->orderBy('id')->get() as $user) {
                if (now()->greaterThan($stopAsking)) {
                    $asked['unchecked']++;

                    continue;
                }

                $next = $this->whereToNext($user, $part['unit']);

                if ($next === null) {
                    $asked['unanswered']++;
                } elseif ($next instanceof Unit) {
                    $asked['moved_away']++;
                    $canceled += $user->unit_id === null ? 0 : $this->openBookings->openOf([(int) $user->id])->count();
                } elseif (!in_array($next, [self::STAYS, self::ADDED_BY_HAND], true)) {
                    $retired[] = (int) $user->id;
                    $asked['unit_not_sent'] += $next === self::LEAVES_UNSENT_UNIT ? 1 : 0;
                }
            }
        }

        $byRank = $this->peopleByRank($listed, $staying, $unit);

        return ['ok' => true, 'message' => '', 'unit' => $unit, 'ranks' => $byRank['ranks'], 'counts' => [
            'total' => count($plan['rows']),
            'created' => count($valid) - $existing,
            'existing' => $existing,
            'moved' => count($moved),
            'skipped' => count($plan['rows']) - count($valid),
            'deleted' => count($retired),
            ...$asked,
            'canceled_bookings' => $canceled + $this->openBookings->openOf($retired)->count(),
            'merged' => $plan['counts']['merged'],
            'unknown_rank' => $byRank['unknown'],
        ]];
    }

    private function withTheirUsers(array $people): array
    {
        [$numbers, $ids] = $this->listed($people);
        $users = User::query()
            ->where(fn (Builder $query) => $query->whereIn('personal_number', $numbers)->orWhereIn('personal_id', $ids))
            ->with(['roles', 'rank'])
            ->get();
        $byNumber = $users->whereNotNull('personal_number')->keyBy('personal_number');
        $byId = $users->whereNotNull('personal_id')->keyBy('personal_id');

        return array_map(fn (array $person): array => [
            'person' => $person,
            'user' => $byNumber[$person['personal_number']] ?? ($person['personal_id'] === null ? null : ($byId[$person['personal_id']] ?? null)),
        ], $people);
    }

    private function staysOnPreview(User $user, ?array $listedRank, Unit $unit): bool
    {
        try {
            return $this->staysWithItsLeadingRank($user, $listedRank, $unit);
        } catch (RuntimeException) {
            return false;
        }
    }

    private function peopleByRank(array $listed, array $staying, Unit $unit): array
    {
        $ranks = Rank::query()->orderBy('id')->get();
        $byVaticanId = $ranks->keyBy('vatican_id');
        $people = [];
        $unknown = 0;

        foreach ($listed as ['person' => $person, 'user' => $user]) {
            $rank = $this->rankOf($person['rank'], $byVaticanId);
            $unknown += $person['rank'] !== null && $rank === null ? 1 : 0;

            if ($user !== null && ($user->isSuperAdmin() || in_array((int) $user->id, $staying, true))) {
                continue;
            }

            $rankId = (int) ($rank?->id ?? $user?->rank_id ?? RankRoleGroups::NO_RANK);
            $isHere = $user !== null && !$user->is_deleted && (int) $user->unit_id === (int) $unit->id;
            $people[$rankId] ??= ['new' => 0, 'existing' => 0];
            $people[$rankId][$isHere ? 'existing' : 'new']++;
        }

        $rows = $ranks->filter(fn (Rank $rank): bool => isset($people[$rank->id]))->map(fn (Rank $rank): array => [
            'id' => (int) $rank->id,
            'name' => $rank->name,
            ...$people[$rank->id],
            'gets_car_booking' => $rank->grantsCarBooking() && $this->hasCarBooking((int) $unit->id),
        ])->values()->all();

        if (isset($people[RankRoleGroups::NO_RANK])) {
            $rows[] = ['id' => RankRoleGroups::NO_RANK, 'name' => 'ללא דרגה', ...$people[RankRoleGroups::NO_RANK], 'gets_car_booking' => false];
        }

        return ['ranks' => $rows, 'unknown' => $unknown];
    }

    private function goneQuery(Unit $unit, array $rows): Builder
    {
        [$numbers, $ids] = $this->listed($rows);

        return User::query()
            ->where('unit_id', $unit->id)
            ->where('is_deleted', false)
            ->where(fn (Builder $asked) => $asked
                ->where('is_added_by_hand', true)
                ->orWhere(fn (Builder $missing) => $missing
                    ->where(fn (Builder $query) => $query->whereNull('personal_number')->orWhereNotIn('personal_number', $numbers))
                    ->where(fn (Builder $query) => $query->whereNull('personal_id')->orWhereNotIn('personal_id', $ids))));
    }

    private function listed(array $rows): array
    {
        $numbers = [];
        $ids = [];

        foreach ($rows as $person) {
            if (preg_match(PersonLookupService::PERSONAL_NUMBER_REGEX, (string) $person['personal_number']) === 1) {
                $numbers[(string) $person['personal_number']] = true;
            }

            if (!blank($person['personal_id'] ?? null)) {
                $ids[(string) $person['personal_id']] = true;
            }
        }

        return [array_map('strval', array_keys($numbers)), array_map('strval', array_keys($ids))];
    }

    private function freeOrNull(string $column, ?string $value, ?int $userId): ?string
    {
        if (blank($value)) {
            return null;
        }

        $taken = User::query()->where($column, $value)->when($userId, fn ($query) => $query->where('id', '!=', $userId))->exists();

        if ($taken) {
            Log::warning("vatican:sync-users: the {$column} Vatican gave belongs to another user, so it was not filled in.");

            return null;
        }

        return $value;
    }

    private function hatalVaticanUnit(): ?Unit
    {
        $wanted = $this->normalizeName($this->hatalName(), keepNumber: true);

        return Unit::withVatican()->whereNotNull('vatican_id')->where('is_active', true)->get()
            ->first(fn (Unit $unit): bool => $this->normalizeName((string) $unit->vatican_name, keepNumber: true) === $wanted);
    }

    private function hatalName(): string
    {
        return (string) config('services.vatican.hatal_unit_name', 'חט"ל');
    }

    private function normalizeName(string $name, bool $keepNumber = false): string
    {
        $name = str_replace(['"', "'", '״', '׳', '“', '”'], '', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        return $keepNumber ? $name : trim((string) preg_replace('/\s+\d+$/u', '', $name));
    }

    private function failed(string $message): array
    {
        Log::error('Vatican sync: ' . $message);

        return ['ok' => false, 'message' => $message, 'counts' => []];
    }
}
