<?php

namespace App\Http\Requests;

use App\Domain\Org\VaticanPlacement;
use App\Domain\Workflow\Workflow;
use App\Enums\BookingTypeEnum;
use App\Enums\FieldTypeEnum;
use App\Http\Resources\RequesterFormResource;
use App\Models\FormField;
use App\Models\OptionField;
use App\Services\PersonLookupService;
use App\Services\RequesterService;
use App\Support\AttachmentGuidance;
use App\Support\FieldValueValidator;
use App\Support\MultiChoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;

class StoreBookingRequest extends FormRequest
{
    public function authorize(): bool
    {
        $bookingTypeId = (int) $this->route('bookingTypeId');
        $available = app(RequesterService::class)->availableBookingTypeIds(Auth::user());

        return in_array($bookingTypeId, $available, true);
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('comment') && is_string($this->input('comment'))) {
            $this->merge(['comment' => Workflow::normalizeComment($this->input('comment'))]);
        }
    }

    public function rules(): array
    {
        $bookingTypeId = (int) $this->route('bookingTypeId');

        return [
            'values'   => ['nullable', 'array'],
            'values.*' => ['nullable'],
            'option_values'   => ['nullable', 'array'],
            'option_values.*' => ['nullable', 'string', 'max:255'],
            'files'    => match (true) {
                !BookingTypeEnum::allowsRequesterAttachments($bookingTypeId) => ['prohibited'],
                AttachmentGuidance::isRequiredFor($bookingTypeId) => ['required', 'array', 'min:1', 'max:10'],
                default => ['nullable', 'array', 'max:10'],
            },
            'files.*'  => ['file', 'max:10240', 'mimes:jpg,jpeg,png,gif,webp,pdf'],
            'comment'  => ['nullable', 'string', 'max:' . Workflow::COMMENT_MAX_LENGTH, 'regex:' . Workflow::COMMENT_REGEX],
        ];
    }

    public function messages(): array
    {
        return [
            'files.required' => 'יש לצרף לפחות קובץ אחד',
            'files.min'    => 'יש לצרף לפחות קובץ אחד',
            'files.max'    => 'ניתן לצרף עד 10 קבצים',
            'files.prohibited' => 'לקריאות תקשוב לא ניתן לצרף קבצים',
            'files.*.max'  => 'גודל קובץ מרבי הוא 10MB',
            'files.*.mimes' => 'סוגי קבצים מותרים: תמונות ו-PDF בלבד',
            'comment.max'   => 'ההערה ארוכה מ-' . Workflow::COMMENT_MAX_LENGTH . ' תווים',
            'comment.regex' => Workflow::COMMENT_CHARACTERS_ERROR,
        ];
    }

    public function withValidator(\Illuminate\Contracts\Validation\Validator $validator): void
    {
        $validator->after(function (\Illuminate\Contracts\Validation\Validator $v) {
            $bookingTypeId = (int) $this->route('bookingTypeId');
            $unitId = (int) Auth::user()->unit_id;
            $submitted = $this->input('values', []);
            $typed = $this->input('option_values', []);

            $rootFields = FormField::where('booking_type_id', $bookingTypeId)
                ->where('unit_id', $unitId)
                ->whereNull('form_field_id')
                ->where('is_active', '!=', false)
                ->get();

            foreach ($rootFields->filter(fn (FormField $field): bool => $field->isHandlerField()) as $handlerField) {
                if (array_key_exists((string) $handlerField->id, $submitted) || array_key_exists($handlerField->id, $submitted)) {
                    $v->errors()->add("values.{$handlerField->id}", 'שדה זה אינו ניתן למילוי בשלב ההגשה');
                }
            }

            foreach ($rootFields->reject(fn (FormField $field): bool => $field->isHandlerField()) as $field) {
                $fieldId = (string) $field->id;
                $value = $submitted[$fieldId] ?? null;
                $isEmpty = $value === null || $value === '' || $value === [];

                // otherwise it is neither required nor checked.
                if (is_array($field->depends_on) && isset($field->depends_on['field'])) {
                    $parent = $rootFields->firstWhere('field_name', $field->depends_on['field']);
                    $parentValue = $parent ? (string) ($submitted[(string) $parent->id] ?? '') : '';
                    $parentLabel = $parentValue !== '' ? (OptionField::query()->whereKey($parentValue)->value('name') ?? $parentValue) : '';
                    $wanted = (array) ($field->depends_on['values'] ?? []);

                    if ($wanted === [] ? $parentValue === '' : !in_array($parentLabel, $wanted, true)) {
                        continue;
                    }
                }

                if (MultiChoice::appliesTo($field)) {
                    if ($error = $this->multiChoiceError($field, MultiChoice::picked($value))) {
                        $v->errors()->add("values.{$fieldId}", $error);
                    }

                    continue;
                }

                if ($field->is_required && $isEmpty) {
                    $v->errors()->add("values.{$fieldId}", FieldValueValidator::requiredMessage($field));
                    continue;
                }

                if ($isEmpty) {
                    continue;
                }

                // For SELECT fields: value must be a valid option_field_id.
                if ($field->field_type_id == FieldTypeEnum::SELECT->value) {
                    $optionId = (int) $value;
                    $option = OptionField::where('id', $optionId)
                        ->where('form_field_id', $field->id)
                        ->where('is_active', true)
                        ->first();

                    if (!$option) {
                        $v->errors()->add(
                            "values.{$fieldId}",
                            "ערך לא תקין עבור שדה \"{$field->field_display_name}\""
                        );
                        continue;
                    }

                    if (OptionField::where('option_field_id', $option->id)->where('is_active', true)->exists()) {
                        $v->errors()->add("values.{$fieldId}", 'יש לבחור תת-אפשרות');
                        continue;
                    }

                    if (RequesterFormResource::asksForValue($option)) {
                        $text = trim((string) ($typed[$fieldId] ?? ''));
                        if ($text === '') {
                            $v->errors()->add("option_values.{$fieldId}", "יש להזין ערך עבור \"{$option->name}\"");
                        } elseif ((int) $option->field_type_id === FieldTypeEnum::NUMBER->value && !is_numeric($text)) {
                            $v->errors()->add("option_values.{$fieldId}", 'יש להזין מספר');
                        }
                    }

                    continue;
                }

                if ($field->options_source !== null) {
                    if ($error = $this->optionsSourceError($field, (string) $value, $rootFields, $submitted)) {
                        $v->errors()->add("values.{$fieldId}", $error);
                    }

                    continue;
                }

                foreach (FieldValueValidator::errorsFor($field, $value) as $error) {
                    $v->errors()->add("values.{$fieldId}", $error);
                }
            }
        });
    }

    /** A web-only multi-select: at least one option when required, and each one a live, final option of this very field. */
    private function multiChoiceError(FormField $field, array $picked): ?string
    {
        if ($picked === []) {
            return $field->is_required ? FieldValueValidator::requiredMessage($field) : null;
        }

        $invalid = "ערך לא תקין עבור שדה \"{$field->field_display_name}\"";

        foreach ($picked as $item) {
            if (!MultiChoice::isOptionId($item)) {
                return $invalid;
            }
        }

        $ids = MultiChoice::optionIds($picked);

        $live = OptionField::query()
            ->where('form_field_id', $field->id)
            ->where('is_active', true)
            ->whereIn('id', $ids)
            ->count();

        if ($live !== count($ids)) {
            return $invalid;
        }

        return OptionField::query()->whereIn('option_field_id', $ids)->where('is_active', true)->exists()
            ? 'יש לבחור תת-אפשרות'
            : null;
    }

    private function optionsSourceError(FormField $field, string $value, $rootFields, array $submitted): ?string
    {
        if ($field->options_source === VaticanPlacement::UNITS) {
            $units = VaticanPlacement::units()->pluck('vatican_name')->all();

            // Typed until vatican:sync-units has loaded the list.
            return $units === [] || in_array(trim($value), $units, true) || $this->isGivenByVatican($field, $value, $rootFields, $submitted)
                ? FieldValueValidator::errorsFor($field, $value)[0] ?? null
                : 'יש לבחור יחידה מהרשימה';
        }

        if ($field->options_source === VaticanPlacement::DEPARTMENTS) {
            $unitField = $rootFields->firstWhere('options_source', VaticanPlacement::UNITS);
            $departments = VaticanPlacement::departmentsOf(trim((string) ($submitted[(string) $unitField?->id] ?? '')));

            if ($departments === []) {
                return FieldValueValidator::errorsFor($field, $value)[0] ?? null;
            }

            return in_array(trim($value), $departments, true) ? null : 'יש לבחור מחלקה מהרשימה של היחידה שנבחרה';
        }

        $bookingTypeId = (int) $this->route('bookingTypeId');
        $units = RequesterFormResource::wiredUnits($bookingTypeId);

        if ($field->options_source === 'units') {
            return $units->first(fn (\App\Models\Unit $unit): bool => $unit->displayName() === trim($value)) !== null
                ? null
                : 'יש לבחור יחידה מהרשימה';
        }

        if ($field->options_source === 'unit_departments') {
            $unitFieldName = is_array($field->depends_on) ? ($field->depends_on['field'] ?? null) : null;
            $unitField = $unitFieldName !== null
                ? $rootFields->firstWhere('field_name', $unitFieldName)
                : $rootFields->first(fn (FormField $other): bool => $other->options_source === 'units');
            // A form that asks for no unit (מתן סיווג ביטחוני until its seeder adds the unit field) offers the departments of the form's person's unit.
            $unitIds = $units->pluck('id');
            $personUnitId = null;

            if ($unitField !== null) {
                $unitValue = trim((string) ($submitted[(string) $unitField->id] ?? ''));
                $unit = $units->first(fn (\App\Models\Unit $row): bool => $row->displayName() === $unitValue);

                if ($unit === null) {
                    return 'יש לבחור יחידה לפני בחירת המחלקה';
                }

                $unitIds = collect([$unit->id]);
            }

            if ($unitField === null) {
                $personUnitId = $this->personUnitId($rootFields, $submitted, $units);

                if ($personUnitId !== null) {
                    $inUnit = RequesterFormResource::wiredDepartmentsQuery($bookingTypeId, [$personUnitId]);

                    // A unit with no departments of its own falls back to every wired unit's, like the form does.
                    if ($inUnit->exists()) {
                        $unitIds = collect([$personUnitId]);
                    }
                }
            }

            $departments = RequesterFormResource::wiredDepartmentsQuery($bookingTypeId, $unitIds->map(fn ($id): int => (int) $id)->all());

            // With no unit asked and no department wired there is nothing to choose from, so the typed name stands.
            if ($unitField === null && !(clone $departments)->exists()) {
                return null;
            }

            return $departments->where('name', trim($value))->exists()
                    ? null
                    : 'יש לבחור מחלקה מהרשימה של היחידה שנבחרה';
        }

        return null;
    }

    /** Whether Vatican gives this very value to the person the request is about: it may know a unit our nightly list does not have yet. */
    private function isGivenByVatican(FormField $field, string $value, $rootFields, array $submitted): bool
    {
        $lookupField = $rootFields->firstWhere('lookup_source', 'person');
        $personalNumber = trim((string) ($submitted[(string) $lookupField?->id] ?? ''));

        return $personalNumber !== ''
            && (app(PersonLookupService::class)->byPersonalNumber($personalNumber)['person'][$field->autofill_key] ?? null) === trim($value);
    }

    /**
     * The unit whose departments a unit-less form offers: the unit of the person the form's person-lookup field names
     * (local user first, then Vatican's unit name matched to a wired unit), else the submitter's own unit.
     */
    private function personUnitId($rootFields, array $submitted, $units): ?int
    {
        $own = Auth::user()->unit_id === null ? null : (int) Auth::user()->unit_id;
        $lookupField = $rootFields->first(fn (FormField $other): bool => $other->lookup_source === 'person');
        $number = $lookupField === null ? '' : trim((string) ($submitted[(string) $lookupField->id] ?? ''));

        if ($number === '') {
            return $own;
        }

        $local = \App\Models\User::query()->where('personal_number', $number)->where('is_deleted', false)->orderBy('id')->first();

        if ($local !== null && $local->unit_id !== null) {
            return (int) $local->unit_id;
        }

        try {
            $name = trim((string) (app(\App\Services\PersonLookupService::class)->byPersonalNumber($number)['person']['unit'] ?? ''));
        } catch (\Throwable) {
            $name = '';
        }

        if ($name !== '') {
            $unit = $units->first(fn (\App\Models\Unit $row): bool => $row->displayName() === $name || $row->name === $name);

            if ($unit !== null) {
                return (int) $unit->id;
            }
        }

        return $own;
    }
}
