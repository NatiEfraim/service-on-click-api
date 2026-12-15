<?php

namespace App\Support;

use App\Enums\BookingTypeEnum;
use App\Enums\FieldTypeEnum;
use App\Models\FormField;

/**
 * A multi-select on a web-only form (ביטחון מידע, תקשוב): the requester picks any number of the field's options, and
 * each chosen option is its own booking_values row - the shape the mobile import already writes, and the one the value
 * formatter, the options editor's "in use" check and the settings card already read.
 *
 * The camp forms are left as they are: they follow the mobile app's shapes, where a "multi_select" may hold a plain
 * value (the rooms' start time is one).
 */
final class MultiChoice
{
    public static function appliesTo(FormField $field): bool
    {
        return (int) $field->field_type_id === FieldTypeEnum::MULTI_SELECT->value
            && BookingTypeEnum::isWebOnlyId((int) $field->booking_type_id);
    }

    /**
     * What the screen sent, as a list - values[id][]=… arrives as an array, a lone id is a list of one. Blanks dropped.
     *
     * @return list<mixed>
     */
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

    /**
     * The picked option ids, each once.
     *
     * @return list<int>
     */
    public static function optionIds(mixed $value): array
    {
        $ids = array_map('intval', array_filter(self::picked($value), [self::class, 'isOptionId']));

        return array_values(array_unique($ids));
    }
}
