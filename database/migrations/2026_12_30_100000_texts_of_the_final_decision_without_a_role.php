<?php

use App\Enums\ActionTypeEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TEXTS_BEFORE = [
        4 => 'מפקד תחום אישר את ההזמנה',
        5 => 'מפקד תחום דחה את ההזמנה',
        6 => 'מפקד תחום סגר את ההזמנה לאחר שהטיפול בה הסתיים',
        7 => 'מפקד תחום ביטל את ההזמנה',
    ];

    public function up(): void
    {
        foreach (array_keys(self::TEXTS_BEFORE) as $id) {
            $this->describe($id, ActionTypeEnum::from($id)->getDescription());
        }
    }

    public function down(): void
    {
        foreach (self::TEXTS_BEFORE as $id => $text) {
            $this->describe($id, $text);
        }
    }

    private function describe(int $id, string $text): void
    {
        DB::table('action_types')->where('id', $id)->update(['description' => $text]);
    }
};
