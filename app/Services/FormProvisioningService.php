<?php

namespace App\Services;

use App\Enums\BookingTypeEnum;
use App\Enums\SystemDomainEnum;
use App\Enums\UnitEnum;
use App\Models\FormField;
use App\Models\OptionField;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class FormProvisioningService
{
    public function ensureFor(int $unitId, int $bookingTypeId): void
    {
        if ($unitId === (int) UnitEnum::H->getUnitId() || !BookingTypeEnum::isWebOnlyId($bookingTypeId)) {
            return;
        }

        if ($this->formsOf($unitId, $bookingTypeId)->isNotEmpty()) {
            return;
        }

        $source = $this->formsOf((int) UnitEnum::H->getUnitId(), $bookingTypeId);

        if ($source->isEmpty()) {
            return;
        }

        try {
            DB::transaction(function () use ($source, $unitId, $bookingTypeId): void {
                $this->copyOptions($source, $this->copyFields($source, $unitId, $bookingTypeId), $bookingTypeId);
            });
        } catch (\Throwable $e) {
            Log::error("FormProvisioningService: could not copy booking type {$bookingTypeId} to unit {$unitId}: " . $e->getMessage());
        }
    }

    private function formsOf(int $unitId, int $bookingTypeId): Collection
    {
        return FormField::query()
            ->where('unit_id', $unitId)
            ->where('booking_type_id', $bookingTypeId)
            ->orderBy('id')
            ->get();
    }

    private function copyFields(Collection $source, int $unitId, int $bookingTypeId): array
    {
        $domain = SystemDomainEnum::ofBookingTypeId($bookingTypeId);
        $map = [];

        foreach ($source as $field) {
            $copy = $field->replicate(['uuid']);
            $copy->unit_id = $unitId;
            $copy->form_field_id = null;
            $copy->id = FormField::nextSeededIdFor($domain);
            $copy->save();

            $map[(int) $field->id] = (int) $copy->id;
        }

        foreach ($source as $field) {
            if ($field->form_field_id !== null && isset($map[(int) $field->form_field_id])) {
                FormField::query()->whereKey($map[(int) $field->id])->update(['form_field_id' => $map[(int) $field->form_field_id]]);
            }
        }

        return $map;
    }

    private function copyOptions(Collection $source, array $fieldIdMap, int $bookingTypeId): void
    {
        $domain = SystemDomainEnum::ofBookingTypeId($bookingTypeId);

        $options = OptionField::query()
            ->whereIn('form_field_id', $source->pluck('id')->all())
            ->orderBy('id')
            ->get();

        $map = [];

        foreach ($options as $option) {
            $newFieldId = $fieldIdMap[(int) $option->form_field_id] ?? null;

            if ($newFieldId === null) {
                continue;
            }

            $copy = $option->replicate(['uuid']);
            $copy->form_field_id = $newFieldId;
            $copy->option_field_id = null;
            $copy->id = OptionField::nextSeededIdFor($domain);
            $copy->save();

            $map[(int) $option->id] = (int) $copy->id;
        }

        foreach ($options as $option) {
            if ($option->option_field_id !== null && isset($map[(int) $option->id], $map[(int) $option->option_field_id])) {
                OptionField::query()->whereKey($map[(int) $option->id])->update(['option_field_id' => $map[(int) $option->option_field_id]]);
            }
        }
    }
}
