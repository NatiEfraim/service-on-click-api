<?php

use App\Enums\FormFieldEnum;
use App\Enums\UnitEnum;
use App\Models\FormField;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $name = FormFieldEnum::IN_UNIT_SUPPLY_ADDRESS->getFormFieldName();
        $address = $this->field(FormFieldEnum::OUT_UNIT_SUPPLY_ADDRESS);
        $time = $this->field(FormFieldEnum::IN_UNIT_SUPPLY_TIME);

        if ($address === null || $time === null || $this->field(FormFieldEnum::IN_UNIT_SUPPLY_ADDRESS) !== null) {
            return;
        }

        $occupant = FormField::query()->find(FormField::IN_UNIT_SUPPLY_ADDRESS_ID);

        if ($occupant !== null) {
            throw new RuntimeException("form field id {$occupant->id} is shared with the mobile application and belongs to '{$name}', here it is taken by '{$occupant->field_name}' - move that field first.");
        }

        $ownNumber = Schema::hasColumn('form_fields', 'application_id') ? ['application_id' => FormField::IN_UNIT_SUPPLY_ADDRESS_ID] : [];

        DB::table('form_fields')->insert($ownNumber + [
            'id' => FormField::IN_UNIT_SUPPLY_ADDRESS_ID,
            'uuid' => (string) Str::uuid(),
            'booking_type_id' => $time->booking_type_id,
            'field_name' => $name,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ] + $address->getRawOriginal());

        FormField::query()->findOrFail(FormField::IN_UNIT_SUPPLY_ADDRESS_ID)->placeAfter($time);
    }

    public function down(): void
    {
        DB::table('form_fields')
            ->where('id', FormField::IN_UNIT_SUPPLY_ADDRESS_ID)
            ->where('field_name', FormFieldEnum::IN_UNIT_SUPPLY_ADDRESS->getFormFieldName())
            ->delete();
    }

    private function field(FormFieldEnum $field): ?FormField
    {
        return FormField::query()->where('unit_id', UnitEnum::H->value)->where('field_name', $field->getFormFieldName())->first();
    }
};
