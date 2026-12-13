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

    /**
     * Puts rows back in line for the next file after a change their own columns do not show - since 2026-12-13, the
     * booking types linked to a unit or a department. The Eloquent builder moves updated_at as well, so an export that
     * read the row before this change can no longer mark it as sent (markExported() compares that version); no model
     * event fires.
     *
     * @param array<int, int|string> $ids
     */
    public static function markWaiting(array $ids): int
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids === []) {
            return 0;
        }

        return static::query()->whereIn('id', $ids)->update(['is_exported' => false]);
    }
}
