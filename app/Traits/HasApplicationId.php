<?php

namespace App\Traits;

use App\Domain\Org\OrgRules;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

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

            static::query()->withoutGlobalScopes()->whereKey($id)->toBase()->update(['application_id' => $applicationId]);

            $row->setAttribute('application_id', $applicationId);
            $row->syncOriginalAttribute('application_id');
        });
    }

    public function applicationId(): int
    {
        return (int) ($this->application_id ?? $this->getKey());
    }

    protected function isKnownToTheApplication(): bool
    {
        return true;
    }

    protected static function rowsOfTheApplication(): Builder
    {
        return static::query()->withoutGlobalScopes();
    }

    protected static function releaseApplicationId(int $number, int $exceptId): void
    {
    }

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

    public static function freeNumber(int $id): int
    {
        if (!static::query()->withoutGlobalScopes()->whereKeyNot($id)->where('application_id', $id)->exists()) {
            return $id;
        }

        return static::numberAboveEverything();
    }

    protected static function numberAboveEverything(): int
    {
        return max((int) static::query()->withoutGlobalScopes()->max('application_id'), (int) static::query()->withoutGlobalScopes()->max('id')) + 1;
    }
}
