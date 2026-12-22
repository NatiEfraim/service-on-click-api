<?php

namespace App\Services;

use App\Enums\BookingTypeEnum;
use App\Enums\HttpStatusCodeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Rank;
use App\Models\Unit;
use App\Models\User;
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
    ) {
    }

    public const SLICES = 10;

    public const SLICE_MAX_ROWS = 200;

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
            $this->applySlice($kind, $plan['rows'], $counts, $plan['unit']);

            return $this->finish($kind, $plan['rows'], $counts, $plan['unit']);
        };

        return $kind === 'users' ? $run() : DB::transaction($run);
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

        $seen = array_values(array_filter(
            array_column($rows, 'personal_number'),
            fn ($number): bool => preg_match(PersonLookupService::PERSONAL_NUMBER_REGEX, (string) $number) === 1,
        ));
        [$counts['deleted'], $counts['kept_with_role']] = $this->deleteTheGone($unit, $seen);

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

        return ['ok' => true, 'message' => '', 'counts' => ['created' => 0, 'updated' => 0, 'restored' => 0, 'unchanged' => 0, 'in_other_unit' => 0, 'skipped' => 0, 'deleted' => 0, 'kept_with_role' => 0, 'car_booking_granted' => 0, 'unknown_rank' => 0], 'rows' => array_values($people), 'unit' => $unit];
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

        $inOtherUnit = $user->unit_id !== null && (int) $user->unit_id !== (int) $unit->id;

        if ($user->unit_id === null) {
            $user->unit_id = $unit->id;
        }

        $dirty = $user->isDirty();
        $user->save();

        if ($user->roles()->doesntExist()) {
            $this->users->ensureUserRole($user, [BookingTypeEnum::CAR_BOOKING]);
        }

        $carBooking = $this->grantCarBookingByRank($user, $rank ?? $user->rank()->first());

        if ($wasDeleted) {
            $user->markRolesChanged();
            $this->record('restored', $user, $before);

            return ['restored', $carBooking];
        }

        $action = $inOtherUnit ? 'in_other_unit' : ($dirty || $carBooking ? 'updated' : 'unchanged');
        $this->record($action, $user, $before);

        return [$action, $carBooking];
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
            'is_deleted' => (bool) $user->is_deleted,
            'roles' => $user->roles()->pluck('name')->sort()->implode(', '),
            'car_booking' => $user->permissions()->where('name', (string) PermissionEnum::USER->keyForBooking(BookingTypeEnum::CAR_BOOKING))->exists(),
            'bookings' => $user->exists ? DB::table('bookings')->where('user_id', $user->id)->count() : 0,
        ];
    }

    private function deleteTheGone(Unit $unit, array $seen): array
    {
        $deleted = 0;
        $kept = 0;

        $gone = $this->goneFrom($unit, $seen);

        foreach ($gone as $user) {
            if ($this->isSpecial($user)) {
                $kept++;
                Log::info("vatican:sync-users: user {$user->id} ({$user->personal_number}) is not in Vatican but holds a managing role, so was kept.");
                $this->changes[] = ['action' => 'kept_with_role', 'id' => (int) $user->id, 'before' => $this->snapshot($user), 'after' => $this->snapshot($user)];
                continue;
            }

            $before = $this->snapshot($user);
            $user->tokens()->delete();
            $user->permissions()->detach();
            $user->delete();
            Log::info("vatican:sync-users: user {$user->id} ({$user->personal_number}) is not in Vatican: deleted for good, with {$before['bookings']} bookings.");
            $this->changes[] = ['action' => 'deleted', 'id' => (int) $user->id, 'before' => $before, 'after' => null];
            $deleted++;
        }

        return [$deleted, $kept];
    }

    public function previewUsers(?Unit $target = null): array
    {
        $plan = $this->prepare('users', $target);

        if (!$plan['ok']) {
            return $plan;
        }

        $valid = array_values(array_filter(
            $plan['rows'],
            fn (array $person): bool => preg_match(PersonLookupService::PERSONAL_NUMBER_REGEX, (string) $person['personal_number']) === 1,
        ));
        $numbers = array_values(array_unique(array_column($valid, 'personal_number')));
        $ids = array_values(array_filter(array_column($valid, 'personal_id')));
        $knownNumbers = User::query()->whereIn('personal_number', $numbers)->pluck('personal_number')->map(fn ($n): string => (string) $n)->flip();
        $knownIds = User::query()->whereIn('personal_id', $ids)->pluck('personal_id')->map(fn ($n): string => (string) $n)->flip();
        $existing = count(array_filter($valid, fn (array $person): bool => isset($knownNumbers[(string) $person['personal_number']])
            || ($person['personal_id'] !== null && isset($knownIds[(string) $person['personal_id']]))));

        $gone = $this->goneFrom($plan['unit'], $numbers)
            ->reject(fn (User $user): bool => $user->personal_id !== null && in_array((string) $user->personal_id, array_map('strval', $ids), true));
        [$kept, $deleted] = $gone->partition(fn (User $user): bool => $this->isSpecial($user));

        return ['ok' => true, 'message' => '', 'counts' => [
            'total' => count($plan['rows']),
            'created' => count($valid) - $existing,
            'existing' => $existing,
            'skipped' => count($plan['rows']) - count($valid),
            'deleted' => $deleted->count(),
            'deleted_bookings' => $deleted->isEmpty() ? 0 : DB::table('bookings')->whereIn('user_id', $deleted->pluck('id'))->count(),
            'kept_with_role' => $kept->count(),
        ]];
    }

    private function goneFrom(Unit $unit, array $seen): Collection
    {
        return User::query()
            ->where('unit_id', $unit->id)
            ->where(fn ($query) => $query->whereNull('personal_number')->orWhereNotIn('personal_number', array_values(array_unique($seen))))
            ->with('roles')
            ->get();
    }

    private function isSpecial(User $user): bool
    {
        return $user->roles->contains(fn ($role): bool => $role->name !== RoleEnum::USER->toSpatieRoleName());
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
