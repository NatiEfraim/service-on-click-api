<?php

namespace App\Traits;

use App\Domain\Org\OrgRules;
use Illuminate\Database\Eloquent\Builder;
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
 *
 * A row the application never sees - a unit only on Vatican's list, units.in_system false - has a number too, never
 * null (2026-12-14): its own id, or the first number above everything in use, whatever the range, since it never
 * travels. A row of the application always comes first: one that wants the number such a row holds takes it, and that
 * row moves on to the first number above everything in use (releaseApplicationId(), Unit).
 */
trait HasApplicationId
{
    protected static function bootHasApplicationId(): void
    {
        static::created(function (self $row): void {
            if ($row->application_id !== null) {
                return;
            }

            $id = (int) $row->getKey();

            if ($row->isKnownToTheApplication()) {
                $applicationId = static::freeApplicationId($id);
                static::releaseApplicationId($applicationId, $id);
            } else {
                $applicationId = static::freeNumber($id);
            }

            // The query builder: no event fires and updated_at stays, so this is still the one insert the caller made.
            static::query()->withoutGlobalScopes()->whereKey($id)->toBase()->update(['application_id' => $applicationId]);

            $row->setAttribute('application_id', $applicationId);
            $row->syncOriginalAttribute('application_id');
        });
    }

    /** What the application knows this row by. The id answers for a row written outside the models, before it has one. */
    public function applicationId(): int
    {
        return (int) ($this->application_id ?? $this->getKey());
    }

    /** Whether the application knows this row. Every row - unless the model has rows it never sends (Unit). */
    protected function isKnownToTheApplication(): bool
    {
        return true;
    }

    /** The rows whose numbers the application knows. Every row - unless the model has rows it never sends (Unit). */
    protected static function rowsOfTheApplication(): Builder
    {
        return static::query()->withoutGlobalScopes();
    }

    /** A row the application never sees gives $number up for one of the application's. Nothing to do here: only Unit has such rows. */
    protected static function releaseApplicationId(int $number, int $exceptId): void
    {
    }

    /** The row's own id while it is in range and no other row of the application answers to it, else the first number above everything the application uses, else the lowest free one. */
    public static function freeApplicationId(int $id): int
    {
        $max = OrgRules::APPLICATION_ID_MAX;

        if ($id <= $max && !static::rowsOfTheApplication()->whereKeyNot($id)->where('application_id', $id)->exists()) {
            return $id;
        }

        $next = max((int) static::rowsOfTheApplication()->max('application_id'), (int) static::rowsOfTheApplication()->max('id')) + 1;

        if ($next <= $max) {
            return $next;
        }

        // What every other row of the application answers to: its application_id, or - one that has none yet - its id.
        // A row the application never sees answers to nothing here: it gives its number up (releaseApplicationId()).
        $taken = [];

        foreach (static::rowsOfTheApplication()->whereKeyNot($id)->whereNotNull('application_id')->pluck('application_id') as $applicationId) {
            $taken[(int) $applicationId] = true;
        }

        foreach (static::rowsOfTheApplication()->whereKeyNot($id)->whereNull('application_id')->pluck('id') as $rowId) {
            $taken[(int) $rowId] = true;
        }

        for ($candidate = 1; $candidate <= $max; $candidate++) {
            if (!isset($taken[$candidate])) {
                return $candidate;
            }
        }

        throw new RuntimeException(static::class . ": every application id from 1 to {$max} is taken.");
    }

    /** A number for a row the application never sees: its own id while no row at all answers to it, else the first number above everything in use. No range: it never travels. */
    public static function freeNumber(int $id): int
    {
        if (!static::query()->withoutGlobalScopes()->whereKeyNot($id)->where('application_id', $id)->exists()) {
            return $id;
        }

        return static::numberAboveEverything();
    }

    /** The first number above every id and every application id of the table. */
    protected static function numberAboveEverything(): int
    {
        return max((int) static::query()->withoutGlobalScopes()->max('application_id'), (int) static::query()->withoutGlobalScopes()->max('id')) + 1;
    }
}
