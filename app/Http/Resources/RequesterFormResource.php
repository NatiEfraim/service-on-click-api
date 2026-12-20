<?php

namespace App\Http\Resources;

use App\Domain\Org\VaticanPlacement;
use App\Models\FormField;
use Illuminate\Support\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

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
            'section'            => $this->sectionEnum()->value,
            'col_span'           => (int) ($this->col_span ?? 1),
            'lookup_source'      => $this->lookup_source,
            'autofill_key'       => $this->autofill_key,
            'hint'               => $this->hint,
            'help_url'           => $this->help_url,
            'autofill_locked'    => (bool) ($this->autofill_locked ?? true),
            'depends_on'         => $this->depends_on,
            'options_source'     => $this->options_source,
            'field_type'         => [
                'id'   => $this->fieldType?->id,
                'name' => $this->fieldType?->name,
            ],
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

    public static function liveOptions(string $source, int $bookingTypeId): ?array
    {
        if ($source === 'units') {
            return self::wiredUnits($bookingTypeId)
                ->map(fn (\App\Models\Unit $unit): array => self::liveOption($unit->displayName(), $unit->name))
                ->values()->all();
        }

        if ($source === 'unit_departments') {
            $units = self::wiredUnits($bookingTypeId);
            $unitNames = $units->mapWithKeys(fn (\App\Models\Unit $unit): array => [(int) $unit->id => $unit->displayName()]);

            return self::wiredDepartmentsQuery($bookingTypeId, $unitNames->keys()->all())
                ->orderBy('unit_id')->orderBy('name')->get()
                ->map(fn (\App\Models\Department $department): array => self::departmentOption($department, $unitNames[(int) $department->unit_id] ?? null))
                ->values()->all();
        }

        if ($source === VaticanPlacement::UNITS) {
            return VaticanPlacement::units()
                ->map(fn (\App\Models\Unit $unit): array => self::liveOption((string) $unit->vatican_name, $unit->vatican_id))
                ->all();
        }

        if ($source === VaticanPlacement::DEPARTMENTS) {
            return VaticanPlacement::departments()
                ->map(fn (\App\Models\Department $department): array => self::departmentOption($department, $department->unit->vatican_name))
                ->all();
        }

        return null;
    }

    /** An option that is no row of option_fields: its id is the name itself, the value the request keeps. */
    private static function liveOption(string $name, ?string $code): array
    {
        return [
            'id'           => $name,
            'name'         => $name,
            'code'         => $code,
            'is_input'     => false,
            'has_category' => false,
            'field_type'   => null,
            'children'     => null,
        ];
    }

    /** $unitName is the unit as the form's unit field names it: the screen shows the departments of the unit chosen there. */
    private static function departmentOption(\App\Models\Department $department, ?string $unitName): array
    {
        return [...self::liveOption($department->name, $department->applicationName()), 'unit_id' => (int) $department->unit_id, 'unit_name' => $unitName];
    }

    public static function wiredUnits(int $bookingTypeId)
    {
        return \App\Models\Unit::query()
            ->where('is_deleted', false)
            ->whereIn('id', \App\Models\UnitHasBookingType::query()->where('booking_type_id', $bookingTypeId)->select('unit_id'))
            ->orderBy('id')
            ->get();
    }

    public static function wiredDepartmentsQuery(int $bookingTypeId, array $unitIds): \Illuminate\Database\Eloquent\Builder
    {
        return \App\Models\Department::query()
            ->where('is_active', true)
            ->whereIn('unit_id', $unitIds)
            ->where(fn ($query) => $query
                ->whereDoesntHave('departmentHasBookingTypes')
                ->orWhereHas('departmentHasBookingTypes', fn ($wired) => $wired->where('booking_type_id', $bookingTypeId)));
    }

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
