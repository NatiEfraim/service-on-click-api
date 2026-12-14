<?php

namespace App\Traits;

use App\Domain\Org\OrgRules;
use RuntimeException;

/**
 * `application_id`: the number the mobile application knows a unit or a department by - the ONE id the two systems
 * share. The org file carries it (unit_id / department_id), the users file carries it as each person's unit_id and
 * department_id, and the application keeps it as its `web_id`.
 *
 * It defaults to the row's own id: a row saved without one gets its id right after the insert. Should another row
 * already answer to that number (somebody typed it in on the organization screen earlier), the new row takes the first
 * number above every id and every application id in use - two rows never share one. Every number stays within
 * OrgRules::APPLICATION_ID_MAX (9,999, the schemas' id range): past it - a unit taken from far down Vatican's list, say -
 * the lowest number nobody answers to.
 */
trait HasApplicationId
{
    protected static function bootHasApplicationId(): void
    {
        static::created(function (self $row): void {
            // A unit only in Vatican's list (units.in_system false) is not known to the application, so gets no number.
            if ($row->application_id !== null || $row->getAttribute('in_system') === false) {
                return;
            }

            $applicationId = static::freeApplicationId((int) $row->getKey());

            // The query builder: no event fires and updated_at stays, so this is still the one insert the caller made.
            static::query()->withoutGlobalScopes()->whereKey($row->getKey())->toBase()->update(['application_id' => $applicationId]);

            $row->setAttribute('application_id', $applicationId);
            $row->syncOriginalAttribute('application_id');
        });
    }

    /** What the application knows this row by. The id answers for a row written outside the models, before it has one. */
    public function applicationId(): int
    {
        return (int) ($this->application_id ?? $this->getKey());
    }

    /** The row's own id while it is in range and no other row answers to it, else the first number above everything in use, else the lowest free one. */
    public static function freeApplicationId(int $id): int
    {
        $max = OrgRules::APPLICATION_ID_MAX;

        if ($id <= $max && !static::query()->withoutGlobalScopes()->whereKeyNot($id)->where('application_id', $id)->exists()) {
            return $id;
        }

        $next = max((int) static::query()->withoutGlobalScopes()->max('application_id'), (int) static::query()->withoutGlobalScopes()->max('id')) + 1;

        if ($next <= $max) {
            return $next;
        }

        // What every other row answers to: its application_id, or - a row of this system that has none yet - its id.
        // A unit only on Vatican's list (hidden by the global scope) answers to nothing.
        $taken = [];

        foreach (static::query()->withoutGlobalScopes()->whereKeyNot($id)->whereNotNull('application_id')->pluck('application_id') as $applicationId) {
            $taken[(int) $applicationId] = true;
        }

        foreach (static::query()->whereKeyNot($id)->whereNull('application_id')->pluck('id') as $rowId) {
            $taken[(int) $rowId] = true;
        }

        for ($candidate = 1; $candidate <= $max; $candidate++) {
            if (!isset($taken[$candidate])) {
                return $candidate;
            }
        }

        throw new RuntimeException(static::class . ": every application id from 1 to {$max} is taken.");
    }
}
