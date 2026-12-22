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

class UnitHasBookingTypeSeeder extends Seeder
{
    public function run(): void
    {
        $bookingTypesIds = BookingType::all()->pluck('id');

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
