<?php

namespace App\Traits;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

trait MarksExportedRows
{
    abstract protected static function exportedFields(): array;

    protected static function exportFlag(): string
    {
        return 'is_exported';
    }

    protected static function bootMarksExportedRows(): void
    {
        static::updating(function (self $row): void {
            $row->updated_at = $row->nextVersion();
        });

        static::updated(function (self $row): void {
            if ($row->wasChanged(static::exportedFields())) {
                $row->writeStraight([static::exportFlag() => false]);
            }
        });
    }

    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(fn (): bool => (bool) parent::save($options));
    }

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

    public function markChanged(): void
    {
        $this->writeStraight([static::exportFlag() => false, 'updated_at' => $this->nextVersion()]);
    }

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

    private function writeStraight(array $columns): void
    {
        $this->newQueryWithoutScopes()->whereKey($this->getKey())->toBase()->update($columns);
        $this->forceFill($columns)->syncOriginalAttributes(array_keys($columns));
    }

    private function nextVersion(): Carbon
    {
        return self::versionAfter($this->newQueryWithoutScopes()->whereKey($this->getKey())->toBase()->lockForUpdate()->value('updated_at'));
    }

    private static function versionAfter(?string $last): Carbon
    {
        return $last === null ? now() : now()->max(Carbon::parse($last)->addSecond());
    }
}
