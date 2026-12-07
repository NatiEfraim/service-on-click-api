<?php

namespace App\Traits;

use Illuminate\Database\Eloquent\Builder;

/**
 * The delta flag of a row that travels in an r2b file (`is_exported`): a row goes out while the flag is 0, and is
 * marked 1 only if it is UNCHANGED since the export read it - the version of a row is its raw `updated_at`. So a
 * change made while the file was being written is never swallowed: that row simply goes out again next round.
 *
 * The write goes through toBase(), which fires no model event, so marking a row as sent never trips the `updating`
 * hook that clears the flag.
 */
trait MarksExportedRows
{
    /** @param array<int|string, string|null> $versions row id => the raw updated_at it was read with */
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
                    ->where('is_exported', false)
                    ->when(
                        (string) $updatedAt === '',
                        fn (Builder $query) => $query->whereNull('updated_at'),
                        fn (Builder $query) => $query->where('updated_at', $updatedAt),
                    )
                    ->toBase()
                    ->update(['is_exported' => true]);
            }
        }

        return $marked;
    }
}
