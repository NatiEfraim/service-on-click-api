<?php

use App\Enums\FieldTypeEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const BARBER = 'advance_time_restrictions_barber_booking';

    private const TRANSPORTATION = 'minimum_advance_days_transportation_booking';

    private const CAR_MAINTENANCE = 'restrictions_car_maintenance_booking';

    private const CAR_MAINTENANCE_DATES = 'restriction_dates_car_maintenance_booking';

    public function up(): void
    {
        $this->change(self::BARBER, 'bookings_limit_time', 'bookings_limit_time', fn (int $hours): int => min(99, (int) ceil($hours / 24)), 'יש לציין כמה ימים מראש לפחות צריך להזמין תור. אפשר להזין עד 99 ימים.');
        $this->change(self::TRANSPORTATION, 'minimum_advance_days', 'bookings_limit_time', fn (int $days): int => min(99, $days), 'יש לציין כמה ימים מלאים לפחות צריכים לעבור בין יום ההזמנה לתאריך ההתחלה. אפשר להזין עד 99 ימים.');

        foreach (DB::table('system_references')->where('name', self::CAR_MAINTENANCE_DATES)->get(['id', 'booking_type_id', 'unit_id']) as $dates) {
            $this->addTheCarMaintenanceLimit($dates);
        }
    }

    public function down(): void
    {
        $this->change(self::BARBER, 'bookings_limit_time', 'bookings_limit_time', fn (int $days): int => $days * 24, 'יש לציין כמה שעות מראש ניתן להזמין תור.');
        $this->change(self::TRANSPORTATION, 'bookings_limit_time', 'minimum_advance_days', fn (int $days): int => $days, 'מספר הימים הקלנדריים המינימלי הנדרש בין מועד ההזמנה לבין תאריך ההתחלה שנבחר.');

        $added = DB::table('system_references')->where('name', self::CAR_MAINTENANCE)->pluck('id');
        DB::table('system_reference_has_form_fields')->whereIn('system_reference_id', $added)->delete();
        DB::table('system_references')->whereIn('id', $added)->delete();
    }

    private function change(string $name, string $from, string $to, Closure $limitOf, string $description): void
    {
        foreach (DB::table('system_references')->where('name', $name)->get(['id', 'value']) as $row) {
            $saved = json_decode((string) $row->value, true);
            $value = is_string($saved) ? json_decode($saved, true) : $saved;
            $changes = ['description' => $description];

            if (is_array($value) && isset($value[$from])) {
                $limit = $limitOf((int) $value[$from]);
                unset($value[$from]);
                $value[$to] = $limit;
                $json = json_encode($value, JSON_UNESCAPED_UNICODE);
                $changes += ['value' => is_string($saved) ? json_encode($json, JSON_UNESCAPED_UNICODE) : $json, 'is_exported' => false, 'updated_at' => now()];
            }

            DB::table('system_references')->where('id', $row->id)->update($changes);
        }
    }

    private function addTheCarMaintenanceLimit(object $dates): void
    {
        $ofThisUnit = ['booking_type_id' => $dates->booking_type_id, 'unit_id' => $dates->unit_id, 'name' => self::CAR_MAINTENANCE];

        if (DB::table('system_references')->where($ofThisUnit)->exists()) {
            return;
        }

        $id = DB::table('system_references')->insertGetId($ofThisUnit + [
            'title' => 'הגבלת זמני הזמנות',
            'description' => 'יש לציין כמה ימים מראש לפחות צריך לתאם שינוע רכב. 0 = אפשר גם להיום. אפשר להזין עד 99 ימים.',
            'field_type_id' => FieldTypeEnum::NUMBER->value,
            'value' => json_encode(json_encode(['bookings_limit_time' => 0])),
            'limit' => false,
            'is_exported' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $links = DB::table('system_reference_has_form_fields')->where('system_reference_id', $dates->id)->pluck('form_field_id');

        DB::table('system_reference_has_form_fields')->insert($links->map(fn ($fieldId): array => [
            'system_reference_id' => $id,
            'form_field_id' => $fieldId,
            'created_at' => now(),
            'updated_at' => now(),
        ])->all());
    }
};
