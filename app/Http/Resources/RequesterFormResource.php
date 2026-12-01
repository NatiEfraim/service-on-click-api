<?php

namespace App\Http\Resources;

use App\Models\FormField;
use Illuminate\Support\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lightweight form-field resource for the requester portal.
 * Returns only the data the submission form needs; no system-reference restrictions.
 */
class RequesterFormResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                 => $this->id,
            'field_name'         => $this->field_name,
            'field_display_name' => $this->field_display_name,
            'is_required'        => (bool) $this->is_required,
            'position'           => (int) $this->position,
            // Where the field sits (requester / handler), its width on a 4-column grid, and the person lookup it triggers / is filled from.
            'section'            => $this->sectionEnum()->value,
            'col_span'           => (int) ($this->col_span ?? 1),
            'lookup_source'      => $this->lookup_source,
            'autofill_key'       => $this->autofill_key,
            // A help line, a link beside the label, whether an autofilled value stays editable, and the field this one depends on.
            'hint'               => $this->hint,
            'help_url'           => $this->help_url,
            'autofill_locked'    => (bool) ($this->autofill_locked ?? true),
            'depends_on'         => $this->depends_on,
            // A live choice list: "units" / "unit_departments" - the options below come from the org tables, and the
            // submission stores the chosen option's id, which for these IS the display name (a plain string value).
            'options_source'     => $this->options_source,
            'field_type'         => [
                'id'   => $this->fieldType?->id,
                'name' => $this->fieldType?->name,
            ],
            // Always an object ("rule" => Hebrew message) or null, whatever shape the column holds.
            'validations'        => $this->normalizedValidations(),
            'options'            => $this->buildOptions(),
            'children'           => $this->buildChildren(),
        ];
    }

    private function buildOptions(): ?array
    {
        if ($this->options_source !== null) {
            return self::liveOptions((string) $this->options_source, (int) $this->booking_type_id);
        }

        if (!$this->relationLoaded('optionField') || $this->optionField->isEmpty()) {
            return null;
        }

        return self::optionTree($this->optionField);
    }

    /**
     * The live choices of an org-driven field, shaped like option rows, IN FULL SYNC with the org screen's wiring
     * (2026-12-01): a units field on booking type X offers only the units WIRED to X (unit_has_booking_types - the
     * "סוגי קריאות" the super admin sets per unit), and the departments list offers those units' active departments -
     * except a department the super admin wired explicitly to OTHER types (department_has_booking_types), which only
     * appears on the types it was wired to. A department with no wiring of its own simply follows its unit.
     * `id` IS the display name - a renderer that posts the chosen option's id posts exactly what the server validates
     * and stores (the name, as text). Department rows also carry unit_id / unit_name, so the list follows the chosen unit.
     * @return ?array<int, array<string, mixed>>
     */
    public static function liveOptions(string $source, int $bookingTypeId): ?array
    {
        if ($source === 'units') {
            return self::wiredUnits($bookingTypeId)
                ->map(fn (\App\Models\Unit $unit): array => [
                    'id'           => $unit->displayName(),
                    'name'         => $unit->displayName(),
                    'code'         => $unit->name,
                    'is_input'     => false,
                    'has_category' => false,
                    'field_type'   => null,
                    'children'     => null,
                ])->values()->all();
        }

        if ($source === 'unit_departments') {
            $units = self::wiredUnits($bookingTypeId);
            $unitNames = $units->mapWithKeys(fn (\App\Models\Unit $unit): array => [(int) $unit->id => $unit->displayName()]);

            return self::wiredDepartmentsQuery($bookingTypeId, $unitNames->keys()->all())
                ->orderBy('unit_id')->orderBy('name')->get()
                ->map(fn (\App\Models\Department $department): array => [
                    'id'           => $department->name,
                    'name'         => $department->name,
                    'code'         => $department->code_name,
                    'unit_id'      => (int) $department->unit_id,
                    'unit_name'    => $unitNames[(int) $department->unit_id] ?? null,
                    'is_input'     => false,
                    'has_category' => false,
                    'field_type'   => null,
                    'children'     => null,
                ])->values()->all();
        }

        return null;
    }

    /** The live units this booking type is wired to, in id order. @return \Illuminate\Support\Collection<int, \App\Models\Unit> */
    public static function wiredUnits(int $bookingTypeId)
    {
        return \App\Models\Unit::query()
            ->where('is_deleted', false)
            ->whereIn('id', \App\Models\UnitHasBookingType::query()->where('booking_type_id', $bookingTypeId)->select('unit_id'))
            ->orderBy('id')
            ->get();
    }

    /**
     * The departments a form of this booking type may offer, within the given units: active, and either unwired
     * (following the unit) or wired to this very type.
     * @param array<int, int> $unitIds
     */
    public static function wiredDepartmentsQuery(int $bookingTypeId, array $unitIds): \Illuminate\Database\Eloquent\Builder
    {
        return \App\Models\Department::query()
            ->where('is_active', true)
            ->whereIn('unit_id', $unitIds)
            ->where(fn ($query) => $query
                ->whereDoesntHave('departmentHasBookingTypes')
                ->orWhereHas('departmentHasBookingTypes', fn ($wired) => $wired->where('booking_type_id', $bookingTypeId)));
    }

    /**
     * Whether choosing this option asks the requester to type a value: marked "type in a value" (is_input), or of a
     * value type - anything but closed text or a list (FormFieldRules::defaultsFor's rule), e.g. a time, a number, a date.
     */
    public static function asksForValue($option): bool
    {
        if ($option->is_input) {
            return true;
        }
        $typeId = (int) ($option->field_type_id ?? 0);

        return $typeId > 0
            && $typeId !== \App\Enums\FieldTypeEnum::TEXT->value
            && !in_array($typeId, \App\Domain\Config\FormFieldRules::OPTION_TYPES, true);
    }

    /**
     * The active choices of a field as a tree, from the field's flat list of options (already loaded, so no queries):
     * each choice says whether the requester types a value with it (is_input, and the value's field_type), whether it
     * is a list with sub-choices (has_category), carries its stable code when it has one, and its sub-choices as children.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function optionTree(Collection $options, ?int $parentId = null): array
    {
        return $options
            ->where('is_active', true)
            ->filter(fn ($opt) => ($opt->option_field_id === null ? null : (int) $opt->option_field_id) === $parentId)
            ->sortBy('id')
            ->map(function ($opt) use ($options) {
                $children = self::optionTree($options, (int) $opt->id);

                return [
                    'id'           => $opt->id,
                    'name'         => $opt->name,
                    'code'         => $opt->code,
                    'is_input'     => self::asksForValue($opt),
                    'has_category' => (bool) $opt->has_category,
                    'field_type'   => $opt->field_type_id ? [
                        'id'   => (int) $opt->field_type_id,
                        'name' => $opt->relationLoaded('fieldType') ? $opt->fieldType?->name : null,
                    ] : null,
                    'children'     => $children ?: null,
                ];
            })
            ->values()
            ->all();
    }

    private function buildChildren(): ?array
    {
        if (!$this->relationLoaded('childFormFields') || $this->childFormFields->isEmpty()) {
            return null;
        }

        return $this->childFormFields
            ->map(fn (FormField $child) => [
                'id'                 => $child->id,
                'field_name'         => $child->field_name,
                'field_display_name' => $child->field_display_name,
                'is_required'        => (bool) $child->is_required,
                'position'           => (int) $child->position,
                'section'            => $child->sectionEnum()->value,
                'col_span'           => (int) ($child->col_span ?? 1),
                'lookup_source'      => $child->lookup_source,
                'autofill_key'       => $child->autofill_key,
                'hint'               => $child->hint,
                'help_url'           => $child->help_url,
                'autofill_locked'    => (bool) ($child->autofill_locked ?? true),
                'depends_on'         => $child->depends_on,
                'field_type'         => [
                    'id'   => $child->fieldType?->id,
                    'name' => $child->fieldType?->name,
                ],
                'validations'  => $child->normalizedValidations(),
                'options'      => $child->relationLoaded('optionField') && $child->optionField->isNotEmpty()
                    ? self::optionTree($child->optionField)
                    : null,
            ])
            ->values()
            ->all();
    }
}
