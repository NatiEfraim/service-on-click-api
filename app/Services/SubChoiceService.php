<?php

namespace App\Services;

use App\Domain\Metrics\SubChoice;
use App\Enums\FieldTypeEnum;
use App\Enums\FormSectionEnum;
use App\Models\FormField;
use App\Models\OptionField;
use Illuminate\Support\Collection;

class SubChoiceService
{
    private array $questions = [];

    public function questions(int $bookingTypeId): array
    {
        $questions = [];

        foreach ($this->load($bookingTypeId) as $question) {
            $choices = array_values(array_filter($question['choices'], fn (SubChoice $choice): bool => $choice->isActive));

            if ($question['is_active'] && $choices !== []) {
                $questions[] = [
                    'label' => $question['label'],
                    'choices' => array_map(fn (SubChoice $choice): array => [
                        'form_field_id' => $choice->formFieldId,
                        'option_field_id' => $choice->optionFieldId,
                        'label' => $choice->label,
                    ], $choices),
                ];
            }
        }

        return $questions;
    }

    public function find(int $bookingTypeId, ?int $formFieldId, ?int $optionFieldId): ?SubChoice
    {
        foreach ($this->load($bookingTypeId) as $question) {
            foreach ($question['choices'] as $choice) {
                if ($choice->is($formFieldId, $optionFieldId)) {
                    return $choice;
                }
            }
        }

        return null;
    }

    private function load(int $bookingTypeId): array
    {
        return $this->questions[$bookingTypeId] ??= $this->build($bookingTypeId);
    }

    private function build(int $bookingTypeId): array
    {
        $fields = FormField::query()
            ->where('booking_type_id', $bookingTypeId)
            ->section(FormSectionEnum::REQUESTER)
            ->orderBy('position')
            ->orderBy('id')
            ->get(['id', 'field_name', 'field_display_name', 'field_type_id', 'form_field_id', 'is_active']);

        $options = OptionField::query()
            ->whereIn('form_field_id', $fields->modelKeys())
            ->orderBy('id')
            ->get(['id', 'name', 'form_field_id', 'option_field_id', 'is_active']);

        $selects = $fields->whereIn('field_type_id', FieldTypeEnum::choiceListTypeIds());
        $questions = [];

        foreach ($selects->whereNull('form_field_id')->groupBy('field_name') as $copies) {
            $label = ($copies->firstWhere('is_active', true) ?? $copies->first())->field_display_name;
            $children = $selects->whereIn('form_field_id', $copies->modelKeys());

            $questions[] = [
                'label' => $label,
                'is_active' => $copies->contains('is_active', true),
                'choices' => $children->isNotEmpty()
                    ? $children->groupBy('field_name')->map(fn (Collection $same): SubChoice => $this->ofFields($same, $label, $fields))->values()->all()
                    : $options->whereNull('option_field_id')->whereIn('form_field_id', $copies->modelKeys())->groupBy('name')
                        ->map(fn (Collection $same): SubChoice => $this->ofOptions($same, $label, $options))->values()->all(),
            ];
        }

        return $questions;
    }

    private function ofFields(Collection $same, string $question, Collection $fields): SubChoice
    {
        return new SubChoice(
            formFieldId: (int) $same->min('id'),
            optionFieldId: null,
            label: ($same->firstWhere('is_active', true) ?? $same->first())->field_display_name,
            question: $question,
            isActive: $same->contains('is_active', true),
            copyIds: $same->modelKeys(),
            answerFieldIds: $this->withDescendants($same->modelKeys(), $fields, 'form_field_id'),
            answerOptionIds: [],
        );
    }

    private function ofOptions(Collection $same, string $question, Collection $options): SubChoice
    {
        return new SubChoice(
            formFieldId: null,
            optionFieldId: (int) $same->min('id'),
            label: $same->first()->name,
            question: $question,
            isActive: $same->contains('is_active', true),
            copyIds: $same->modelKeys(),
            answerFieldIds: [],
            answerOptionIds: $this->withDescendants($same->modelKeys(), $options, 'option_field_id'),
        );
    }

    private function withDescendants(array $ids, Collection $rows, string $parentColumn): array
    {
        $all = $ids;

        while (($ids = $rows->whereIn($parentColumn, $ids)->whereNotIn('id', $all)->modelKeys()) !== []) {
            $all = [...$all, ...$ids];
        }

        return $all;
    }
}
