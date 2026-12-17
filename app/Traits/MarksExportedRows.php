<?php

namespace App\Traits;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The export flag of a row that travels in an r2b file - users.is_exported_role, and is_exported of units, departments,
 * ranks and system_references. One rule for all of them:
 *
 *   false   the row waits. Only the waiting rows go out, to the bucket or to the FTP.
 *   true    the FTP export sent the row as it is now (markExported()). The bucket export never turns the flag.
 *
 * A change to a column the file carries (exportedFields()) turns it back to false. A change the row's own columns do not
 * show - a person's roles, the booking types linked to a unit - does it through markChanged() or markWaiting().
 *
 * updated_at is the version of the row: markExported() marks only a row that still has the one the export read, and every
 * change gives the row a later one. So what changes while a file is on its way is never taken for sent.
 */
trait MarksExportedRows
{
    /** @return array<int, string> the columns the file carries: a change to one of them sends the row again */
    abstract protected static function exportedFields(): array;

    /** The column that holds the flag. */
    protected static function exportFlag(): string
    {
        return 'is_exported';
    }

    protected static function bootMarksExportedRows(): void
    {
        // Whatever a save changes, updated_at only moves on: save() alone would put now() there, which may be the version
        // an export has just read, or behind it.
        static::updating(function (self $row): void {
            $row->updated_at = $row->nextVersion();
        });

        // After the save and not in it: save() writes only what differs from the model, and an export may have marked the
        // row as sent since the model was loaded.
        static::updated(function (self $row): void {
            if ($row->wasChanged(static::exportedFields())) {
                $row->writeStraight([static::exportFlag() => false]);
            }
        });
    }

    /** In one transaction: the row stays locked from the read of its version to the write of the next one, so two saves at once never share one. */
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(fn (): bool => (bool) parent::save($options));
    }

    /**
     * Marks the rows an export sent - those that are still as it read them. toBase(): no event fires and updated_at stays.
     *
     * @param array<int|string, string|null> $versions row id => the raw updated_at it was read with
     */
    public static function markExported(array $versions): int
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
                    ->where(static::exportFlag(), false)
                    ->when(
                        (string) $updatedAt === '',
                        fn (Builder $query) => $query->whereNull('updated_at'),
                        fn (Builder $query) => $query->where('updated_at', $updatedAt),
                    )
                    ->toBase()
                    ->update([static::exportFlag() => true]);
            }
        }

        return $marked;
    }

    /** The row waits for the next file, with everything it has by then - after a change its own columns do not show. */
    public function markChanged(): void
    {
        $this->writeStraight([static::exportFlag() => false, 'updated_at' => $this->nextVersion()]);
    }

    /**
     * markChanged() for many rows at once.
     *
     * @param array<int, int|string> $ids
     */
    public static function markWaiting(array $ids): int
    {
        return DB::transaction(function () use ($ids): int {
            $marked = 0;

            foreach (array_chunk(array_unique(array_map('intval', $ids)), 2000) as $chunk) {
                $idsByVersion = [];

                foreach (static::query()->whereIn('id', $chunk)->toBase()->lockForUpdate()->pluck('updated_at', 'id') as $id => $last) {
                    $idsByVersion[self::versionAfter($last)->toDateTimeString()][] = $id;
                }

                foreach ($idsByVersion as $version => $rows) {
                    $marked += static::query()->whereIn('id', $rows)->toBase()->update([static::exportFlag() => false, 'updated_at' => $version]);
                }
            }

            return $marked;
        });
    }

    /** Past the event and past what the model believes is in the table; the model then knows what was written. */
    private function writeStraight(array $columns): void
    {
        $this->newQueryWithoutScopes()->whereKey($this->getKey())->toBase()->update($columns);
        $this->forceFill($columns)->syncOriginalAttributes(array_keys($columns));
    }

    private function nextVersion(): Carbon
    {
        return self::versionAfter($this->newQueryWithoutScopes()->whereKey($this->getKey())->toBase()->lockForUpdate()->value('updated_at'));
    }

    /** Now, or one second past the last version when that one is of this very second (and then it is ahead of the clock). */
    private static function versionAfter(?string $last): Carbon
    {
        return $last === null ? now() : now()->max(Carbon::parse($last)->addSecond());
    }
}
