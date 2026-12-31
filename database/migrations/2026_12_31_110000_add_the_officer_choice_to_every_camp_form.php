<?php

use App\Models\BookingType;
use App\Models\FormField;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const COPIED_FROM = 106;

    public function up(): void
    {
        $names = FormField::officerFieldNames();
        $model = DB::table('form_fields')->where('field_name', $names[self::COPIED_FROM])->first();

        if ($model === null) {
            return;
        }

        $hasOwnNumber = Schema::hasColumn('form_fields', 'application_id');

        foreach (FormField::OFFICER_FIELDS_WITH_NAMES as $id => $bookingType) {
            $bookingTypeId = $bookingType->getBookingTypeId();
            $occupant = DB::table('form_fields')->where('id', $id)->value('field_name');

            if ($occupant === $names[$id] || $bookingTypeId === null || BookingType::query()->whereKey($bookingTypeId)->doesntExist()) {
                continue;
            }

            if ($occupant !== null) {
                throw new RuntimeException("form field id {$id} is shared with the mobile application and belongs to '{$names[$id]}', here it is taken by '{$occupant}' - move that field first.");
            }

            DB::table('form_fields')->insert([
                'id' => $id,
                'uuid' => (string) Str::uuid(),
                'booking_type_id' => $bookingTypeId,
                'field_name' => $names[$id],
                'version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ] + ($hasOwnNumber ? ['application_id' => $id] : []) + (array) $model);
        }
    }

    public function down(): void
    {
        $names = FormField::officerFieldNames();

        foreach (array_keys(FormField::OFFICER_FIELDS_WITH_NAMES) as $id) {
            DB::table('form_fields')->where('id', $id)->where('field_name', $names[$id])->delete();
        }
    }
};
