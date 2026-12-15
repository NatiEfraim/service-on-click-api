<?php

namespace Database\Seeders\ProdSeeders;

use App\Enums\BookingTypeEnum;
use App\Enums\UnitEnum;
use App\Models\BookingType;
use App\Models\Department;
use App\Models\DepartmentHasBookingType;
use App\Models\Unit;
use App\Models\UnitHasBookingType;
use Illuminate\Database\Seeder;

/**
 * Wires מפקדת המחנה (H) to every booking type, and then makes every department's wiring EXPLICIT (2026-12-01): a
 * department that has no booking-type rows at all inherits its unit's current set, so the org dialogs show the truth.
 * A department that already has rows - the super admin refined it - is left exactly as it is, so the seeder never
 * fights the org screen.
 */
class UnitHasBookingTypeSeeder extends Seeder
{
    public function run(): void
    {
        $bookingTypesIds = BookingType::all()->pluck('id');

        // The org file carries the application's booking types of every unit and department (2026-12-13): a link this
        // run adds for one of them goes out in the next org file.
        $applicationTypeIds = BookingTypeEnum::mobileSyncedIds();
        $unitsToSend = [];
        $departmentsToSend = [];

        foreach ($bookingTypesIds as $bookingTypesId) {
            $link = UnitHasBookingType::updateOrCreate([
                'unit_id' => UnitEnum::H->value,
                'booking_type_id' => $bookingTypesId,
            ]);

            if ($link->wasRecentlyCreated && in_array((int) $bookingTypesId, $applicationTypeIds, true)) {
                $unitsToSend[] = UnitEnum::H->value;
            }
        }

        $unitTypes = UnitHasBookingType::query()->get(['unit_id', 'booking_type_id'])->groupBy('unit_id');
        $wiredDepartmentIds = DepartmentHasBookingType::query()->distinct()->pluck('department_id')->all();

        foreach (Department::query()->whereNotIn('id', $wiredDepartmentIds)->get(['id', 'unit_id']) as $department) {
            foreach ($unitTypes[(int) $department->unit_id] ?? [] as $link) {
                $created = DepartmentHasBookingType::query()->firstOrCreate([
                    'department_id' => $department->id,
                    'booking_type_id' => (int) $link->booking_type_id,
                ])->wasRecentlyCreated;

                if ($created && in_array((int) $link->booking_type_id, $applicationTypeIds, true)) {
                    $departmentsToSend[] = (int) $department->id;
                }
            }
        }

        Unit::markWaiting($unitsToSend);
        Department::markWaiting($departmentsToSend);
    }
}
