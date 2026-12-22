<?php

namespace App\Support;

use App\Enums\BookingTypeEnum;
use App\Enums\FieldTypeEnum;
use App\Models\FormField;

final class MultiChoice
{
    public static function appliesTo(FormField $field): bool
    {
        return (int) $field->field_type_id === FieldTypeEnum::MULTI_SELECT->value
            && BookingTypeEnum::isWebOnlyId((int) $field->booking_type_id);
    }

    public static function picked(mixed $value): array
    {
        return array_values(array_filter(
            is_array($value) ? $value : [$value],
            fn (mixed $item): bool => $item !== null && (!is_string($item) || trim($item) !== ''),
        ));
    }

    public static function isOptionId(mixed $item): bool
    {
        return is_int($item) || (is_string($item) && ctype_digit($item));
    }

    public static function optionIds(mixed $value): array
    {
        $ids = array_map('intval', array_filter(self::picked($value), [self::class, 'isOptionId']));

        return array_values(array_unique($ids));
    }
}
