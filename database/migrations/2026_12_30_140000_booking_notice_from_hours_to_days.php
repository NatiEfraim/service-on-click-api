<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const REFERENCES = [
        'restrictions_car_booking' => 'רכב',
        'restrictions_in_unit_food_booking' => 'מזון',
        'restrictions_out_unit_food_booking' => 'מזון',
    ];

    public function up(): void
    {
        $this->change(
            fn (int $hours): int => min(99, (int) ceil($hours / 24)),
            fn (string $what): string => "יש לציין כמה ימים מראש לפחות צריך להזמין {$what}. אפשר להזין עד 99 ימים.",
        );
    }

    public function down(): void
    {
        $this->change(
            fn (int $days): int => $days * 24,
            fn (string $what): string => "יש לציין ממתי יוכלו להתקבל הזמנות. כתבו את כמות השעות המינימלית שלקוח יכול להזמין {$what}.",
        );
    }

    private function change(Closure $limitOf, Closure $descriptionOf): void
    {
        foreach (self::REFERENCES as $name => $what) {
            foreach (DB::table('system_references')->where('name', $name)->get(['id', 'value']) as $row) {
                $saved = json_decode((string) $row->value, true);
                $value = is_string($saved) ? json_decode($saved, true) : $saved;
                $changes = ['description' => $descriptionOf($what)];

                if (is_array($value) && isset($value['bookings_limit_time'])) {
                    $value['bookings_limit_time'] = $limitOf((int) $value['bookings_limit_time']);
                    $json = json_encode($value, JSON_UNESCAPED_UNICODE);
                    $changes += ['value' => is_string($saved) ? json_encode($json, JSON_UNESCAPED_UNICODE) : $json, 'is_exported' => false];
                }

                DB::table('system_references')->where('id', $row->id)->update($changes);
            }
        }
    }
};
