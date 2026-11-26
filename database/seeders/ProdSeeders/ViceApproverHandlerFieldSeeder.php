<?php

namespace Database\Seeders\ProdSeeders;

use App\Enums\BookingTypeEnum;
use App\Enums\DepartmentEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\PayloadSectionEnum;
use App\Enums\UnitEnum;
use App\Models\FormField;
use App\Models\OptionField;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The web rows of the mobile-owned "בחירת רמ"ד תו"ב" selects on the OUT-unit food (10) and transportation (8) forms,
 * PINNED to the exact mobile ids (fields 106/107, options 351-356 / 357-362): the b2r booking files carry these raw
 * ids and ImportBookingService maps by id, like every other shared field. The mobile app owns the fields - it decides
 * which options a requester may pick (its option_field_has_users table) - and the web only displays the imported
 * choice, so they are seeded INACTIVE (never on the web forms or the field-management screens) with ACTIVE option rows.
 * Mobile flow-switch round of 2026-11-25 (after the relabel round the same day): field 106 moved IN PLACE from
 * in-unit (11) to out-unit food (10) with the new field_name, and a SIXTH group 'ליד' was appended per field - a
 * fresh mobile seed now lays the options as 351-356 under field 106 and 357-362 under field 107 (verified against
 * the live mobile DB).
 * Departments round of 2026-11-26: every option stands for a department (option_fields.department_id, DepartmentEnum,
 * the same ids on the mobile app) and carries the department's name ('ליד' -> 'לי"ד', 'אדרת' -> 'אדר"ת', renamed in
 * place); the bookings of both types get the department of their chosen option (bookings.department_id).
 */
class ViceApproverHandlerFieldSeeder extends Seeder
{
    /** The options' departments in mobile id order: 351-356 under field 106, 357-362 under field 107. */
    private const OPTION_DEPARTMENTS = [
        DepartmentEnum::ECONOMY_AND_HQ,
        DepartmentEnum::BORDERS_AND_EXPOSURE,
        DepartmentEnum::STRIKE_AND_FIRE,
        DepartmentEnum::ROBOTICS_AND_MANEUVER,
        DepartmentEnum::ADERET,
        DepartmentEnum::LID,
    ];

    public function run(): void
    {
        $fields = [
            106 => ['booking_type' => BookingTypeEnum::OUT_UNIT_FOOD_BOOKING, 'field_name' => 'vice_approver_handler_out_unit_food_booking', 'first_option_id' => 351, 'position' => 125],
            107 => ['booking_type' => BookingTypeEnum::TRANSPORTATION_BOOKING, 'field_name' => 'vice_approver_handler_transportation_booking', 'first_option_id' => 357, 'position' => 135],
        ];

        foreach ($fields as $fieldId => $definition) {
            $bookingTypeId = $definition['booking_type']->getBookingTypeId();

            if (!$bookingTypeId) {
                continue;
            }

            $formField = $this->pinField($fieldId, $bookingTypeId, $definition['field_name'], $definition['position']);

            foreach (self::OPTION_DEPARTMENTS as $index => $department) {
                $this->pinOption($definition['first_option_id'] + $index, $formField, $department);
            }

            $this->backfillBookingDepartments($formField);
        }
    }

    /** Bookings of the field's type without a department get the department of the option chosen in this field. */
    private function backfillBookingDepartments(FormField $formField): void
    {
        $rows = DB::table('booking_values')
            ->join('option_fields', 'option_fields.id', '=', 'booking_values.option_field_id')
            ->where('booking_values.form_field_id', $formField->id)
            ->whereNotNull('option_fields.department_id')
            ->get(['booking_values.booking_id', 'option_fields.department_id']);

        foreach ($rows as $row) {
            DB::table('bookings')
                ->where('id', $row->booking_id)
                ->whereNull('department_id')
                ->update(['department_id' => $row->department_id]);
        }
    }

    /** Upserts the field at its pinned mobile id; a row in the way means an un-renumbered database - stop loudly. */
    private function pinField(int $fieldId, int $bookingTypeId, string $fieldName, int $position): FormField
    {
        $formField = FormField::query()
            ->where('unit_id', UnitEnum::H->value)
            ->where('booking_type_id', $bookingTypeId)
            ->where('field_name', $fieldName)
            ->first();

        $occupant = FormField::query()->find($fieldId);

        if ($occupant && $occupant->field_name !== $fieldName) {
            throw new \RuntimeException(
                "ViceApproverHandlerFieldSeeder: form field id {$fieldId} is taken by '{$occupant->field_name}' - "
                . 'move the web-only fields out of the mobile-shared band first (docs/frontend-field-id-alignment-guide.md).'
            );
        }

        if ($formField && (int) $formField->id !== $fieldId) {
            throw new \RuntimeException(
                "ViceApproverHandlerFieldSeeder: '{$fieldName}' sits at id {$formField->id} but the shared-id contract pins it to {$fieldId} - "
                . 'renumber it first (docs/frontend-field-id-alignment-guide.md).'
            );
        }

        if (!$formField) {
            $formField = new FormField([
                'unit_id' => UnitEnum::H->value,
                'booking_type_id' => $bookingTypeId,
                'field_name' => $fieldName,
            ]);
            $formField->id = $fieldId;
        }

        $formField->fill([
            'field_display_name' => 'בחירת רמ"ד תו"ב',
            'field_type_id' => FieldTypeEnum::SELECT->value,
            // The mobile validates ('יש לבחור רמ"ד תו"ב'); here the field is display-only, so no rules and not required.
            'field_validations' => null,
            'editable' => 0,
            'is_required' => 0,
            'is_input' => 0,
            'payload_section_id' => PayloadSectionEnum::NONE->value,
            'position' => $position,
            // Display-only: never offered on the web forms or the field-management screens.
            'is_active' => 0,
        ])->save();

        return $formField;
    }

    /**
     * Upserts one option at its pinned mobile id with its department, active so the imported choice resolves and displays.
     * An existing row is matched by its department (its old name included: 'ליד' is LID), so a rename never trips the checks.
     */
    private function pinOption(int $optionId, FormField $formField, DepartmentEnum $department): void
    {
        $standsFor = fn (OptionField $row): bool => (int) $row->department_id === $department->value
            || DepartmentEnum::fromName($row->name) === $department;

        $option = OptionField::query()
            ->where('form_field_id', $formField->id)
            ->get()
            ->first($standsFor);

        $occupant = OptionField::query()->find($optionId);

        if ($occupant && ((int) $occupant->form_field_id !== (int) $formField->id || !$standsFor($occupant))) {
            throw new \RuntimeException(
                "ViceApproverHandlerFieldSeeder: option id {$optionId} is taken by '{$occupant->name}' (field {$occupant->form_field_id}) - "
                . 'move the web-only options out of the mobile-shared band first (docs/frontend-field-id-alignment-guide.md).'
            );
        }

        if ($option && (int) $option->id !== $optionId) {
            throw new \RuntimeException(
                "ViceApproverHandlerFieldSeeder: option '{$department->displayName()}' of field {$formField->id} sits at id {$option->id} but the shared-id contract pins it to {$optionId} - "
                . 'renumber it first (docs/frontend-field-id-alignment-guide.md).'
            );
        }

        if (!$option) {
            $option = new OptionField(['form_field_id' => $formField->id]);
            $option->id = $optionId;
        }

        $option->fill([
            'name' => $department->displayName(),
            'department_id' => $department->value,
            'field_type_id' => FieldTypeEnum::TEXT->value,
            'has_category' => 0,
            'gender' => 0,
            'is_input' => 0,
            'payload_section_id' => PayloadSectionEnum::SELECTS->value,
            'is_active' => 1,
        ])->save();
    }
}
