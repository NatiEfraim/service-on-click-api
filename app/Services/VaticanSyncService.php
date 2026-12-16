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

/**
 * The nightly copies from Vatican (routes/console.php):
 *  - syncUnits (00:00, vatican:sync-units): Vatican's unit list into `units` - a unit only Vatican has is a row with
 *    in_system false, which the super admin may turn into a unit of the system. Vatican's name goes to vatican_name;
 *    our letter and display name stay. A unit that no longer comes back is only marked is_active false.
 *  - syncRanks (00:05, vatican:sync-ranks): Vatican's rank list into `ranks` - name and sap_id as Vatican has them, a
 *    new or changed rank waits for the export (is_exported false), one that no longer comes back is only marked
 *    is_active false.
 *  - syncUsers (00:15, vatican:sync-users): the people of חט"ל. Found by the name of the Vatican unit
 *    (services.vatican.hatal_unit_name), brought into the unit of ours linked to it (units.vatican_id): a person
 *    already here is updated, a new one is created as a plain user, and a plain user of that unit who is no longer in
 *    Vatican is marked deleted. Each person's rank goes to users.rank_id (so the ranks sync runs first), and a person
 *    whose rank grants car booking (Rank::CAR_BOOKING_NAMES: סגן, סרן) has role USER with user_1 - nobody else gets car
 *    booking from here.
 */
class VaticanSyncService
{
    /**
     * Every person syncUsers() touched, for the --report file: [action, user id, before, after]. before/after are
     * snapshots (snapshot()); before is null for a new person. Kept in memory, so a dry run reports it too.
     * @var array<int, array{action: string, id: ?int, before: ?array<string, mixed>, after: ?array<string, mixed>}>
     */
    private array $changes = [];

    private ?Permission $carBookingPermission = null;

    /** @return array<int, array{action: string, id: ?int, before: ?array<string, mixed>, after: ?array<string, mixed>}> */
    public function changes(): array
    {
        return $this->changes;
    }

    public function __construct(
        private readonly VaticanService $vatican,
        private readonly UserService $users,
    ) {
    }

    /** @return array{ok: bool, message: string, counts: array<string, int>} */
    public function syncUnits(): array
    {
        $units = $this->vatican->units();

        if ($units instanceof HttpStatusCodeEnum) {
            return $this->failed('Vatican did not return the units (' . $units->name . '); nothing was changed.');
        }

        // An empty list is a Vatican problem, not "every unit is gone": marking them all inactive would empty the select.
        if ($units === []) {
            return $this->failed('Vatican returned no units; nothing was changed.');
        }

        $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'deactivated' => 0, 'linked' => 0];
        $now = now();

        DB::transaction(function () use ($units, $now, &$counts): void {
            // First: a unit of ours made before the Vatican list takes its Vatican id, so it is not added twice.
            $counts['linked'] = $this->linkExistingUnits($units);
            $seen = [];

            foreach ($units as $row) {
                $seen[] = $row['vatican_id'];
                $unit = Unit::withVatican()->where('vatican_id', $row['vatican_id'])->first();

                if ($unit === null) {
                    // A unit only Vatican has: in the table for the "new unit" picker, invisible to the rest of the system.
                    $unit = new Unit(['name' => '', 'vatican_id' => $row['vatican_id'], 'in_system' => false, 'is_exported' => true, 'is_deleted' => false]);
                }

                $unit->fill(['vatican_name' => $row['name'], 'is_active' => true]);
                $key = !$unit->exists ? 'created' : ($unit->isDirty() ? 'updated' : 'unchanged');
                $unit->synced_at = $now;
                $unit->save();
                $counts[$key]++;
            }

            $counts['deactivated'] = Unit::withVatican()
                ->whereNotNull('vatican_id')
                ->where('is_active', true)
                ->whereNotIn('vatican_id', array_values(array_unique($seen)))
                ->toBase()
                ->update(['is_active' => false, 'updated_at' => $now]);
        });

        return ['ok' => true, 'message' => 'Vatican units synced.', 'counts' => $counts];
    }

    /**
     * Vatican's rank list into `ranks`, found again by vatican_id. Name and sap_id follow Vatican (null included); a
     * rank that is new, changed, or no longer listed waits for the export (is_exported false - Rank::booted() for the
     * changes, the bulk deactivation sets it itself). Rows are never deleted: one Vatican stops listing (or deletes) is
     * only marked is_active false, and is active again if it comes back.
     * @return array{ok: bool, message: string, counts: array<string, int>}
     */
    public function syncRanks(): array
    {
        $ranks = $this->vatican->ranks();

        if ($ranks instanceof HttpStatusCodeEnum) {
            return $this->failed('Vatican did not return the ranks (' . $ranks->name . '); nothing was changed.');
        }

        // An empty list is a Vatican problem, not "every rank is gone": deactivating them all would gain nothing.
        if ($ranks === []) {
            return $this->failed('Vatican returned no ranks; nothing was changed.');
        }

        $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'deactivated' => 0];
        $now = now();

        DB::transaction(function () use ($ranks, $now, &$counts): void {
            $existing = Rank::query()->get()->keyBy('vatican_id');

            foreach ($ranks as $row) {
                $rank = $existing[$row['vatican_id']] ?? new Rank(['vatican_id' => $row['vatican_id'], 'is_exported' => false]);
                $rank->fill(['name' => $row['name'], 'sap_id' => $row['sap_id'], 'is_active' => true]);
                $key = !$rank->exists ? 'created' : ($rank->isDirty() ? 'updated' : 'unchanged');
                $rank->synced_at = $now;
                $rank->save();
                $counts[$key]++;
            }

            $counts['deactivated'] = Rank::query()
                ->where('is_active', true)
                ->whereNotIn('vatican_id', array_column($ranks, 'vatican_id'))
                ->toBase()
                ->update(['is_active' => false, 'is_exported' => false, 'updated_at' => $now]);
        });

        return ['ok' => true, 'message' => 'Vatican ranks synced.', 'counts' => $counts];
    }

    /**
     * With $target (the super admin's manual sync of one unit) its people are synced instead of חט"ל's; only that
     * unit's users are ever touched. A unit that cannot be synced fails with 'guard' => true.
     * @return array{ok: bool, message: string, counts: array<string, int>, guard?: bool}
     */
    public function syncUsers(?Unit $target = null): array
    {
        if ($target !== null) {
            if ($target->vatican_id === null) {
                return $this->failed("Unit {$target->id} is not linked to a Vatican unit: run vatican:sync-units first.") + ['guard' => true];
            }

            if (!$target->in_system || $target->is_deleted || !$target->is_active) {
                return $this->failed("The Vatican unit \"{$target->vatican_name}\" ({$target->vatican_id}) is not an active unit of this system.") + ['guard' => true];
            }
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

        // Nobody at all is far likelier a Vatican problem than a unit that emptied overnight: deleting everyone on it
        // would lock the whole unit out.
        if ($people === []) {
            return $this->failed('Vatican returned nobody for ' . $vaticanName . '; nothing was changed.');
        }

        $counts = ['created' => 0, 'updated' => 0, 'restored' => 0, 'unchanged' => 0, 'in_other_unit' => 0, 'skipped' => 0, 'deleted' => 0, 'kept_with_role' => 0, 'car_booking_granted' => 0, 'unknown_rank' => 0];
        $seen = [];
        $this->changes = [];
        // Vatican gives a rank with its own id of it. Empty until vatican:sync-ranks has run.
        $ranks = Rank::query()->get()->keyBy('vatican_id');
        $unknownRanks = [];

        foreach ($people as $person) {
            if (preg_match(PersonLookupService::PERSONAL_NUMBER_REGEX, (string) $person['personal_number']) !== 1) {
                $counts['skipped']++;
                $this->changes[] = ['action' => 'skipped', 'id' => null, 'before' => null, 'after' => ['personal_number' => $person['personal_number'], 'full_name' => $person['full_name']]];
                continue;
            }

            $seen[] = $person['personal_number'];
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

        [$counts['deleted'], $counts['kept_with_role']] = $this->deleteTheGone($unit, $seen);

        if ($unknownRanks !== []) {
            Log::warning('vatican:sync-users: Vatican gave ranks that are not in the ranks table (' . implode(', ', $unknownRanks) . '), so their people kept the rank they had: run vatican:sync-ranks.');
        }

        return ['ok' => true, 'message' => "The people of {$vaticanName} synced into unit {$unit->name}.", 'counts' => $counts];
    }

    /**
     * Our row of the rank Vatican gave with a person: by Vatican's id of it, or - should Vatican give a bare name - by
     * its name. Null when it gave none, or one vatican:sync-ranks has not brought in.
     * @param ?array{vatican_id: ?string, name: ?string} $given
     * @param Collection<string, Rank> $ranks by vatican_id
     */
    private function rankOf(?array $given, Collection $ranks): ?Rank
    {
        if ($given === null) {
            return null;
        }

        return $given['vatican_id'] !== null ? ($ranks[$given['vatican_id']] ?? null) : $ranks->firstWhere('name', $given['name']);
    }

    /**
     * A unit of ours made before the Vatican list (חט"ל, unit 1, among them) has no vatican_id. It is linked to the
     * Vatican unit of exactly its name (quotes aside) - only when exactly one Vatican unit has that name and no other
     * unit of ours is linked to it already. Anything less certain is left for the super admin. Should Vatican's list
     * already hold that unit as a row of its own (in_system false, nothing points at it), that row gives way.
     *
     * @param array<int, array{vatican_id: string, name: string}> $vaticanUnits
     */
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

    /**
     * @param ?Rank $rank the person's rank by Vatican; null when it gives none, or one that is not in ranks
     * @return array{0: string, 1: bool} the counter this person goes to, and whether their rank gave them car booking now
     */
    private function upsertPerson(array $person, Unit $unit, ?Rank $rank): array
    {
        $user = User::query()->where('personal_number', $person['personal_number'])->first()
            ?? ($person['personal_id'] !== null ? User::query()->where('personal_id', $person['personal_id'])->first() : null);

        if ($user === null) {
            $user = User::create([
                'personal_number' => $person['personal_number'],
                // An ID number another row already holds would break the unique key: the person is still created.
                'personal_id' => $this->freeOrNull('personal_id', $person['personal_id'], null),
                'full_name' => $person['full_name'],
                'phone' => $person['phone'],
                'unit_id' => $unit->id,
                'rank_id' => $rank?->id,
                'is_rank_from_vatican' => $rank !== null,
                'is_deleted' => false,
            ]);
            $user->assignRole(RoleEnum::USER->value);
            // Car booking comes from the rank alone (asked 2026-12-15); every other type of the unit as before.
            $this->users->grantRequesterPermissions($user, [BookingTypeEnum::CAR_BOOKING]);
            $carBooking = $this->grantCarBookingByRank($user, $rank);
            $this->record('created', $user, null);

            return ['created', $carBooking];
        }

        $before = $this->snapshot($user);
        $wasDeleted = (bool) $user->is_deleted;

        // What Vatican knows wins; an empty answer never wipes what we have.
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

        // Someone of another unit here stays where they are: moving a person between units is the super admin's call.
        $inOtherUnit = $user->unit_id !== null && (int) $user->unit_id !== (int) $unit->id;

        if ($user->unit_id === null) {
            $user->unit_id = $unit->id;
        }

        $dirty = $user->isDirty();
        $user->save();

        if ($user->roles()->doesntExist()) {
            $this->users->ensureUserRole($user, [BookingTypeEnum::CAR_BOOKING]);
        }

        // By the rank they have now - the one kept when Vatican gave none.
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

    /**
     * A person whose rank grants car booking (Rank::CAR_BOOKING_NAMES: סגן, סרן) is a requester of CAR_BOOKING in both
     * applications: role USER and the permission user_1, given back whenever something took them away. A managing role
     * stays beside USER, as everywhere; a super admin keeps no per-type permission, so is left alone. Never taken away
     * here - not when the rank changes either; the car booking Excel (importCarBooking:xlsx) takes user_1 from whoever is
     * not in its file, except the people of these ranks.
     * @return bool whether anything was given (the person then goes out in the next users file)
     */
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

    /** user_1; null (and logged) when the permissions were never seeded. */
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

    /** @param ?array<string, mixed> $before */
    private function record(string $action, User $user, ?array $before): void
    {
        $this->changes[] = ['action' => $action, 'id' => (int) $user->id, 'before' => $before, 'after' => $this->snapshot($user->fresh() ?? $user)];
    }

    /** What the report shows of a person. @return array<string, mixed> */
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

    /**
     * DELETES FOR GOOD the people of the unit Vatican no longer lists (decided 2026-12-14: who is not in Vatican is no
     * longer relevant) - plain users only: someone with a managing role (a commander, a handler, the super admin) is
     * never removed by a nightly job; they are counted and logged instead.
     *
     * The database cascades the delete (ON DELETE CASCADE): the person's bookings - with their values, files, images,
     * comments and sync rows - their comments, application logs, barber bookings and vice-approver links all go with
     * them. A booking someone else opened and this person handled stays, its handler emptied. Roles and permissions are
     * detached by Spatie; the person's API tokens are removed here (no foreign key). A person already marked deleted
     * (by an older run, or by hand) is deleted for good too.
     * @param array<int, string> $seen
     * @return array{0: int, 1: int} deleted, kept because of a role
     */
    private function deleteTheGone(Unit $unit, array $seen): array
    {
        $deleted = 0;
        $kept = 0;

        $gone = User::query()
            ->where('unit_id', $unit->id)
            ->where(fn ($query) => $query->whereNull('personal_number')->orWhereNotIn('personal_number', array_values(array_unique($seen))))
            ->with('roles')
            ->get();

        foreach ($gone as $user) {
            $special = $user->roles->contains(fn ($role): bool => $role->name !== RoleEnum::USER->toSpatieRoleName());

            if ($special) {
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

    /** The value, when no other user holds it; else null (and a warning). */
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
        // By Vatican's full name, number included ("חט"ל 99"); only the quote spelling may differ.
        $wanted = $this->normalizeName($this->hatalName(), keepNumber: true);

        return Unit::withVatican()->whereNotNull('vatican_id')->where('is_active', true)->get()
            ->first(fn (Unit $unit): bool => $this->normalizeName((string) $unit->vatican_name, keepNumber: true) === $wanted);
    }

    private function hatalName(): string
    {
        return (string) config('services.vatican.hatal_unit_name', 'חט"ל');
    }

    /**
     * חט"ל, חט״ל and חט''ל are one name: quotes and gershayim are dropped, spaces collapsed. Vatican ends every unit
     * name with the unit's number ("חט"ל 99"); only linking an old unit of ours, named before the list ("חט"ל"),
     * looks past that number - finding חט"ל itself keeps it.
     */
    private function normalizeName(string $name, bool $keepNumber = false): string
    {
        $name = str_replace(['"', "'", '״', '׳', '“', '”'], '', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        return $keepNumber ? $name : trim((string) preg_replace('/\s+\d+$/u', '', $name));
    }

    /** @return array{ok: bool, message: string, counts: array<string, int>} */
    private function failed(string $message): array
    {
        Log::error('Vatican sync: ' . $message);

        return ['ok' => false, 'message' => $message, 'counts' => []];
    }
}
