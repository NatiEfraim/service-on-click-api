<?php

namespace Database\Seeders\ProdSeeders;

use App\Domain\Clearance\ClearanceLevel;
use App\Domain\Workflow\Routes\ClearanceGrantFields;
use App\Enums\BookingTypeEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\SystemDomainEnum;
use App\Enums\UnitEnum;
use App\Models\BookingValue;
use App\Models\FormField;
use App\Models\OptionField;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class InfosecOptionFieldSeeder extends Seeder
{
    public function run(): void
    {
        try {
            DB::beginTransaction();

            $this->seedClearanceGrantOptions();
            $this->seedRemovableMediaOptions();

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('InfosecOptionFieldSeeder failed: ' . $e->getMessage());
            throw $e;
        }
    }

    private function seedClearanceGrantOptions(): void
    {
        $bookingTypeId = BookingTypeEnum::CLEARANCE_GRANT_BOOKING->getBookingTypeId();
        if (!$bookingTypeId) {
            return;
        }

        $levels = [
            'שמור' => ClearanceLevel::RESTRICTED,
            'סודי' => ClearanceLevel::SECRET,
            'סודי ביותר' => ClearanceLevel::TOP_SECRET,
            'סודי ביותר קהילייה' => ClearanceLevel::TOP_SECRET_COMMUNITY,
        ];
        $this->seedOptions($bookingTypeId, ClearanceGrantFields::REQUESTED_LEVEL, $levels);
        $this->retireOtherOptions($bookingTypeId, ClearanceGrantFields::REQUESTED_LEVEL, array_keys($levels));

        $serviceTypes = [
            'חובה' => 'mandatory',
            'קבע' => 'career',
            'אזרח' => 'civilian',
            'מילואים' => 'reserve',
            'יועץ' => 'advisor',
            'פטור' => 'exempt',
        ];
        $this->seedOptions($bookingTypeId, 'service_type', $serviceTypes);
        $this->retireOtherOptions($bookingTypeId, 'service_type', array_keys($serviceTypes));
        $interviewLocations = [
            'עיר הבה"דים' => 'bahadim_city',
            'גדעונים' => 'gideonim',
        ];
        $this->seedOptions($bookingTypeId, 'preferred_interview_location', $interviewLocations);
        $this->retireOtherOptions($bookingTypeId, 'preferred_interview_location', array_keys($interviewLocations));
    }

    private function seedRemovableMediaOptions(): void
    {
        $bookingTypeId = BookingTypeEnum::REMOVABLE_MEDIA_BOOKING->getBookingTypeId();
        if (!$bookingTypeId) {
            return;
        }

        $this->seedOptions($bookingTypeId, 'media_type', [
            'דיסק און קי',
            'כונן חיצוני',
            'דיסק',
            'כרטיס זיכרון',
        ]);
    }

    private function seedOptions(int $bookingTypeId, string $fieldName, array $options): void
    {
        $formField = FormField::where('booking_type_id', $bookingTypeId)
            ->where('unit_id', UnitEnum::H->getUnitId())
            ->where('field_name', $fieldName)
            ->first();

        if (!$formField) {
            Log::warning("InfosecOptionFieldSeeder: form field '{$fieldName}' not found for booking_type_id={$bookingTypeId}");
            return;
        }

        [$floor, $ceiling] = SystemDomainEnum::INFOSEC->optionRange();

        foreach ($options as $key => $value) {
            [$name, $code] = is_string($key) ? [$key, $value] : [$value, null];

            $option = OptionField::query()
                ->where('form_field_id', $formField->id)
                ->where('name', $name)
                ->first();

            if ($option && ((int) $option->id < $floor || (int) $option->id > $ceiling)) {
                throw new \RuntimeException(
                    "InfosecOptionFieldSeeder: option '{$name}' sits at id {$option->id}, outside the ביטחון מידע block {$floor}-{$ceiling} - "
                    . 'renumber first (docs/frontend-system-domains-guide.md).'
                );
            }

            if (!$option) {
                $option = new OptionField([
                    'form_field_id' => $formField->id,
                    'name' => $name,
                ]);
                $option->id = OptionField::nextSeededIdFor(SystemDomainEnum::INFOSEC);
            }

            $option->fill([
                'field_type_id' => FieldTypeEnum::TEXT->getFieldTypeId(),
                'is_active' => true,
                'code' => $code,
            ])->save();
        }
    }

    private function retireOtherOptions(int $bookingTypeId, string $fieldName, array $keep): void
    {
        $formField = FormField::where('booking_type_id', $bookingTypeId)
            ->where('unit_id', UnitEnum::H->getUnitId())
            ->where('field_name', $fieldName)
            ->first();

        if (!$formField) {
            return;
        }

        $stale = OptionField::query()
            ->where('form_field_id', $formField->id)
            ->whereNull('option_field_id')
            ->whereNotIn('name', $keep)
            ->get();

        foreach ($stale as $option) {
            if (BookingValue::query()->where('option_field_id', $option->id)->exists()) {
                $option->update(['is_active' => false]);

                continue;
            }

            $option->delete();
        }
    }
}
