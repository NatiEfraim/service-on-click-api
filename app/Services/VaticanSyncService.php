<?php

namespace App\Services;

use App\Enums\BookingTypeEnum;
use App\Enums\HttpStatusCodeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Enums\StatusBookingEnum;
use App\Models\Booking;
use App\Models\Comment;
use App\Models\Rank;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Permission;

class VaticanSyncService
{
    private array $changes = [];

    private ?Permission $carBookingPermission = null;

    public function changes(): array
    {
        return $this->changes;
    }

    public function __construct(
        private readonly VaticanService $vatican,
        private readonly UserService $users,
        private readonly BookingStatusRecorder $recorder,
        private readonly AuditService $audit,
    ) {
    }

    public const SLICES = 10;

    public const SLICE_MAX_ROWS = 200;

    public const USERS_SLICE_ROWS = 300;

    public const RETIRED_BOOKING_COMMENT = 'בקשה בוטלה באופן אוטומטי עקב משתמש שאינו פעיל במערכת';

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

        $run = function () use ($kind, $plan): array {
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

    public function applySlice(string $kind, array $rows, array &$counts, ?Unit $unit = null): void
    {
        match ($kind) {
            'units' => $this->saveUnits($rows, $counts),
            'ranks' => $this->saveRanks($rows, $counts),
            'users' => $this->savePeople($rows, $counts, $unit),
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

        if (!$target->in_system || $target->is_deleted || !$target->is_active) {
            return $this->failed("The Vatican unit \"{$target->vatican_name}\" ({$target->vatican_id}) is not an active unit of this system.") + ['guard' => true];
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

        if (!$unit->in_system || $unit->is_deleted) {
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

        return ['ok' => true, 'message' => '', 'counts' => ['created' => 0, 'updated' => 0, 'restored' => 0, 'moved' => 0, 'unchanged' => 0, 'skipped' => 0, 'deleted' => 0, 'canceled_bookings' => 0, 'car_booking_granted' => 0, 'unknown_rank' => 0], 'rows' => array_values($people), 'unit' => $unit];
    }

    private function savePeople(array $people, array &$counts, Unit $unit): void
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
                [$action, $carBooking] = DB::transaction(fn (): array => $this->upsertPerson($person, $unit, $rank));
                $counts[$action]++;
                $counts['car_booking_granted'] += $carBooking ? 1 : 0;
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

    private function upsertPerson(array $person, Unit $unit, ?Rank $rank): array
    {
        $user = User::query()->where('personal_number', $person['personal_number'])->first()
            ?? ($person['personal_id'] !== null ? User::query()->where('personal_id', $person['personal_id'])->first() : null);

        if ($user === null) {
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
            $this->users->grantRequesterPermissions($user, [BookingTypeEnum::CAR_BOOKING]);
            $carBooking = $this->grantCarBookingByRank($user, $rank);
            $this->record('created', $user, null);

            return ['created', $carBooking];
        }

        $before = $this->snapshot($user);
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

        $fromUnitId = $user->unit_id === null ? null : (int) $user->unit_id;
        $fromDepartmentId = $user->department_id === null ? null : (int) $user->department_id;
        $moved = $fromUnitId !== null && $fromUnitId !== (int) $unit->id;

        if ($fromUnitId !== (int) $unit->id) {
            $user->unit_id = $unit->id;
            $user->department_id = null;
        }

        $dirty = $user->isDirty();
        $user->save();

        if ($moved && !$user->isSuperAdmin()) {
            $this->resetToPlainUser($user, $unit, $fromUnitId, $fromDepartmentId);
        } elseif ($user->roles()->doesntExist()) {
            $this->users->ensureUserRole($user, [BookingTypeEnum::CAR_BOOKING]);
        }

        $carBooking = $this->grantCarBookingByRank($user, $rank ?? $user->rank()->first());

        if ($wasDeleted) {
            $user->markRolesChanged();
            $this->record('restored', $user, $before);

            return ['restored', $carBooking];
        }

        $action = $moved ? 'moved' : ($dirty || $carBooking ? 'updated' : 'unchanged');
        $this->record($action, $user, $before);

        return [$action, $carBooking];
    }

    private function resetToPlainUser(User $user, Unit $unit, int $fromUnitId, ?int $fromDepartmentId): void
    {
        $roles = $user->getRoleNames()->sort()->values()->all();
        $permissions = $user->getDirectPermissions()->pluck('name')->sort()->values()->all();

        $user->syncPermissions([]);
        $user->syncRoles([RoleEnum::USER->value]);
        $granted = $this->users->grantRequesterPermissions($user, [BookingTypeEnum::CAR_BOOKING]);
        $user->markRolesChanged();

        $this->audit->record([
            'action' => 'user.move',
            'entity_type' => 'user',
            'entity_id' => $user->actorId(),
            'unit_id' => $unit->id,
            'source' => 'automation',
            'before' => ['unit_id' => $fromUnitId, 'department_id' => $fromDepartmentId, 'roles' => $roles, 'permissions' => $permissions],
            'after' => ['unit_id' => (int) $unit->id, 'department_id' => null, 'roles' => [RoleEnum::USER->toSpatieRoleName()], 'permissions' => $granted],
            'reason' => "מופיע ב-Vatican ביחידה {$unit->vatican_name}",
        ]);
    }

    private function grantCarBookingByRank(User $user, ?Rank $rank): bool
    {
        if ($rank === null || !$rank->grantsCarBooking() || $user->hasRole(RoleEnum::SUPER_ADMIN->toSpatieRoleName())) {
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
            'open_bookings' => $user->exists ? $this->openBookingsOf([(int) $user->id])->count() : 0,
        ];
    }

    public function goneIds(Unit $unit, array $rows, int $after = 0, int $limit = self::USERS_SLICE_ROWS): array
    {
        return $this->goneQuery($unit, $rows)
            ->where('id', '>', $after)
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    public function retireSlice(array $userIds, array &$counts, Unit $unit): void
    {
        foreach (User::query()->whereIn('id', $userIds)->where('is_deleted', false)->orderBy('id')->get() as $user) {
            try {
                $canceled = DB::transaction(fn (): int => $this->retire($user, $unit));
                $counts['deleted']++;
                $counts['canceled_bookings'] += $canceled;
            } catch (\Throwable $e) {
                Log::error("vatican:sync-users: user {$user->id} ({$user->personal_number}) was not marked inactive: " . $e->getMessage());
                $counts['skipped']++;
                $this->changes[] = ['action' => 'skipped', 'id' => (int) $user->id, 'before' => null, 'after' => ['personal_number' => $user->personal_number, 'full_name' => $user->full_name, 'error' => $e->getMessage()]];
            }
        }
    }

    private function retire(User $user, Unit $unit): int
    {
        $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
        $before = $this->snapshot($user);
        $roles = $user->getRoleNames()->sort()->values()->all();
        $permissions = $user->getDirectPermissions()->pluck('name')->sort()->values()->all();

        $canceled = $this->cancelOpenBookings($user, $unit);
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
            'unit_id' => $unit->id,
            'source' => 'automation',
            'before' => ['is_deleted' => false, 'roles' => $roles, 'permissions' => $permissions],
            'after' => ['is_deleted' => true, 'roles' => [], 'permissions' => [], 'canceled_bookings' => $canceled, 'released_bookings' => $released],
            'reason' => "לא מופיע ב-Vatican ביחידה {$unit->vatican_name}",
        ]);

        Log::info("vatican:sync-users: user {$user->id} ({$user->personal_number}) is not in Vatican: marked inactive, roles and permissions taken, " . count($canceled) . ' open bookings canceled.');
        $this->changes[] = ['action' => 'deleted', 'id' => (int) $user->id, 'before' => $before, 'after' => $this->snapshot($user->fresh() ?? $user)];

        return count($canceled);
    }

    private function cancelOpenBookings(User $user, Unit $unit): array
    {
        $serials = [];

        foreach ($this->openBookingsOf([(int) $user->id])->orderBy('id')->lockForUpdate()->get() as $booking) {
            $before = ['status_id' => (int) $booking->status_id, 'version' => (int) $booking->version];
            $correlationId = $this->recorder->apply($booking, StatusBookingEnum::CANCELED_BY_USER, $user, 'system');
            Comment::query()->create(['booking_id' => $booking->id, 'user_id' => $user->id, 'comment' => self::RETIRED_BOOKING_COMMENT]);

            $this->audit->record([
                'action' => 'booking.canceled_requester_inactive',
                'entity_type' => 'booking',
                'entity_id' => $booking->serial_number,
                'booking_serial' => $booking->serial_number,
                'unit_id' => $booking->unit_id,
                'booking_type_id' => $booking->booking_type_id,
                'source' => 'automation',
                'before' => $before,
                'after' => ['status_id' => StatusBookingEnum::CANCELED_BY_USER->value, 'version' => (int) $booking->version],
                'reason' => "המבקש אינו מופיע ב-Vatican ביחידה {$unit->vatican_name}",
                'correlation_id' => $correlationId,
            ]);

            $serials[] = $booking->serial_number === null ? (int) $booking->id : (int) $booking->serial_number;
        }

        return $serials;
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

    private function openBookingsOf(array $userIds): Builder
    {
        return Booking::query()->whereIn('user_id', $userIds)->whereNotIn('status_id', StatusBookingEnum::terminalIds());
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
        $moved = User::query()
            ->where(fn (Builder $query) => $query->whereIn('personal_number', $numbers)->orWhereIn('personal_id', $ids))
            ->whereNotNull('unit_id')
            ->where('unit_id', '!=', $unit->id)
            ->count();

        $retired = $this->goneQuery($unit, $plan['rows'])->pluck('id')->map(fn ($id): int => (int) $id)->all();

        return ['ok' => true, 'message' => '', 'counts' => [
            'total' => count($plan['rows']),
            'created' => count($valid) - $existing,
            'existing' => $existing,
            'moved' => $moved,
            'skipped' => count($plan['rows']) - count($valid),
            'deleted' => count($retired),
            'canceled_bookings' => $retired === [] ? 0 : $this->openBookingsOf($retired)->count(),
        ]];
    }

    private function goneQuery(Unit $unit, array $rows): Builder
    {
        [$numbers, $ids] = $this->listed($rows);

        return User::query()
            ->where('unit_id', $unit->id)
            ->where('is_deleted', false)
            ->where(fn (Builder $query) => $query->whereNull('personal_number')->orWhereNotIn('personal_number', $numbers))
            ->where(fn (Builder $query) => $query->whereNull('personal_id')->orWhereNotIn('personal_id', $ids));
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
