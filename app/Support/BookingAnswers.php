<?php

namespace App\Support;

use App\Enums\FieldTypeEnum;
use App\Models\BookingValue;
use App\Models\FormField;
use App\Models\OptionField;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class BookingAnswers
{
    private const LONGEST_EXCEL_NUMBER = '/^(?:0|[1-9]\d{0,10})$/';

    private Collection $fields;

    private Collection $options;

    private array $topFields = [];

    private array $children = [];

    public function __construct(array $bookingTypeIds)
    {
        $this->fields = FormField::query()
            ->whereIn('booking_type_id', $bookingTypeIds)
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->reject(fn (FormField $field): bool => FieldTypeEnum::isUploadFieldTypeId($field->field_type_id))
            ->keyBy('id');

        $this->options = OptionField::query()
            ->with('department:id,name')
            ->whereIn('form_field_id', $this->fields->keys())
            ->get()
            ->keyBy('id');

        foreach ($this->fields as $field) {
            if ($field->form_field_id === null) {
                $this->topFields[$field->booking_type_id][] = $field;
            } else {
                $this->children[$field->form_field_id][] = $field;
            }
        }
    }

    public function questions(int $bookingTypeId, array $answeredFieldIds): array
    {
        $answered = [];

        foreach ($answeredFieldIds as $fieldId) {
            for ($field = $this->fields->get($fieldId); $field !== null; $field = $this->fields->get($field->form_field_id)) {
                $answered[$field->id] = true;
            }
        }

        $questions = [];

        foreach ($this->topFields[$bookingTypeId] ?? [] as $field) {
            if ($field->is_active || isset($answered[$field->id])) {
                $questions[$field->field_name] ??= $field;
            }
        }

        return $questions;
    }

    public function of(int $bookingTypeId, iterable $values): array
    {
        $given = [];

        foreach ($values as $value) {
            $given[$value->form_field_id][] = $value;
        }

        $answers = [];

        foreach ($this->topFields[$bookingTypeId] ?? [] as $field) {
            $answer = $this->answer($field, $given);

            if ($answer !== null && $answer !== '') {
                $answers[$field->field_name] = $answer;
            }
        }

        return $answers;
    }

    public static function asText(\DateTimeInterface|int|string $answer): string
    {
        return $answer instanceof \DateTimeInterface ? $answer->format('Y-m-d') : (string) $answer;
    }

    private function answer(FormField $field, array $given): \DateTimeInterface|int|string|null
    {
        $text = $this->describe($field, $given);
        $isOnlyText = $text !== null && !isset($this->children[$field->id]) && $given[$field->id][0]->option_field_id === null;

        return match (true) {
            !$isOnlyText => $text,
            (int) $field->field_type_id === FieldTypeEnum::DATE->value => self::day($text) ?? $text,
            (int) $field->field_type_id === FieldTypeEnum::NUMBER->value && preg_match(self::LONGEST_EXCEL_NUMBER, $text) === 1 => (int) $text,
            default => $text,
        };
    }

    private function describe(FormField $field, array $given): ?string
    {
        $own = $given[$field->id] ?? null;
        $isAnswered = $own !== null;
        $parts = $isAnswered ? array_filter([$this->ownText($field, $own)], filled(...)) : [];

        foreach ($this->children[$field->id] ?? [] as $child) {
            $text = $this->describe($child, $given);

            if ($text === null) {
                continue;
            }

            $isAnswered = true;
            $parts[] = match (true) {
                $text === '' => $child->field_display_name,
                str_contains($text, ': ') || str_contains($text, ', ') => "{$child->field_display_name} ({$text})",
                default => "{$child->field_display_name}: {$text}",
            };
        }

        return $isAnswered ? implode(', ', $parts) : null;
    }

    private function ownText(FormField $field, array $values): string
    {
        $chosen = array_filter($values, fn (BookingValue $value): bool => $value->option_field_id !== null);

        return $chosen === []
            ? self::plainText((int) $field->field_type_id, $values[0]->value)
            : $this->optionsText($chosen);
    }

    private function optionsText(array $values): string
    {
        $chosen = [];

        foreach ($values as $value) {
            if (($option = $this->options->get($value->option_field_id)) !== null) {
                $chosen[$option->id] = $option->has_category ? '' : self::plainText((int) $option->field_type_id, $value->value);
            }
        }

        $texts = [];
        $parents = [];

        foreach (array_keys($chosen) as $id) {
            $steps = [];

            for ($option = $this->options->get($id); $option !== null; $option = $this->options->get($option->option_field_id)) {
                $name = $option->department?->name ?? $option->name;
                $quantity = $chosen[$option->id] ?? '';
                array_unshift($steps, $quantity === '' ? $name : "{$name}: {$quantity}");
                $parents[$option->option_field_id] = true;
            }

            $texts[$id] = implode(' › ', $steps);
        }

        return implode(', ', array_diff_key($texts, $parents));
    }

    private static function plainText(int $fieldTypeId, mixed $value): string
    {
        return match (true) {
            is_array($value) => implode(', ', array_filter(array_map(fn (mixed $item): string => self::plainText($fieldTypeId, $item), $value), filled(...))),
            is_bool($value) => $value ? 'כן' : 'לא',
            !is_scalar($value) => '',
            $fieldTypeId === FieldTypeEnum::TEL->value => PhoneNumber::display($value),
            in_array($fieldTypeId, [FieldTypeEnum::DATE->value, FieldTypeEnum::MULTI_DATE->value], true) => self::day($value)?->format('Y-m-d') ?? trim((string) $value),
            $fieldTypeId === FieldTypeEnum::TIME->value => preg_replace('/^(\d{1,2}:\d{2}):\d{2}$/', '$1', trim((string) $value)),
            default => trim((string) $value),
        };
    }

    private static function day(mixed $value): ?\DateTimeImmutable
    {
        try {
            $day = FieldTypeEnum::parseDateValue($value) ?? CarbonImmutable::createFromFormat('Y-m-d H:i:s', (string) $value);

            return new \DateTimeImmutable($day->format('Y-m-d'), new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            return null;
        }
    }
}
