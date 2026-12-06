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

/**
 * Form fields and their options are per unit, but the seeders only ever write unit H. A unit handed one of the web-only
 * booking types (ביטחון מידע, תקשוב) would therefore open an empty form - so the first time it gets the type, it gets
 * its own copy of H's. From then on the two are independent: each unit's commander manages their own labels and option
 * lists, which is the only thing the per-unit schema can express.
 *
 * Only the web-only types are copied. The camp types (1-13) are a shared contract with the mobile app, whose field and
 * option ids live in the block the app reads; this service never allocates there.
 */
final class FormProvisioningService
{
    /** Give the unit its own copy of the type's form, unless it already has one. */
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

    /** @return Collection<int, FormField> */
    private function formsOf(int $unitId, int $bookingTypeId): Collection
    {
        return FormField::query()
            ->where('unit_id', $unitId)
            ->where('booking_type_id', $bookingTypeId)
            ->orderBy('id')
            ->get();
    }

    /**
     * @param Collection<int, FormField> $source
     * @return array<int, int> source field id => new field id
     */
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

        // Second pass: a child field points at its parent's NEW id, which exists only once every field is created.
        foreach ($source as $field) {
            if ($field->form_field_id !== null && isset($map[(int) $field->form_field_id])) {
                FormField::query()->whereKey($map[(int) $field->id])->update(['form_field_id' => $map[(int) $field->form_field_id]]);
            }
        }

        return $map;
    }

    /**
     * @param Collection<int, FormField> $source
     * @param array<int, int> $fieldIdMap
     */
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
