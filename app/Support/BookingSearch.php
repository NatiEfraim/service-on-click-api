<?php

namespace App\Support;

use App\Domain\Workflow\Workflow;
use App\Enums\FieldTypeEnum;
use App\Models\FormField;
use Illuminate\Database\Eloquent\Builder;

final class BookingSearch
{
    public static function apply(Builder $query, string $term): Builder
    {
        $term = addcslashes(trim($term), '%_\\');
        $personFieldIds = self::personFieldIds();

        return $query->where(fn (Builder $where) => $where
            ->where('serial_number', 'like', "%{$term}%")
            ->orWhereHas('user', fn (Builder $user) => $user
                ->where('personal_id', 'like', "{$term}%")
                ->orWhere('personal_number', 'like', "{$term}%")
                ->orWhere('full_name', 'like', "%{$term}%"))
            ->when($personFieldIds !== [], fn (Builder $q) => $q->orWhereHas('bookingValue', fn (Builder $values) => $values
                ->whereIn('form_field_id', $personFieldIds)
                ->whereRaw('CAST(value AS CHAR) LIKE ?', ["%{$term}%"]))));
    }

    private static function personFieldIds(): array
    {
        $routeTypeIds = app(Workflow::class)->routeTypeIds();

        return $routeTypeIds === [] ? [] : FormField::query()
            ->whereIn('booking_type_id', $routeTypeIds)
            ->whereIn('field_name', ['personal_id', 'personal_number'])
            ->whereIn('field_type_id', [FieldTypeEnum::TEXT->value, FieldTypeEnum::NUMBER->value])
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }
}
