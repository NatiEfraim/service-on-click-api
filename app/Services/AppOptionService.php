<?php

namespace App\Services;

use App\Domain\Config\FormFieldRules;
use App\Enums\BookingTypeEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\PayloadSectionEnum;
use App\Models\FormField;
use App\Models\OptionField;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class AppOptionService
{
    private const NAME_MAX_LENGTH = 255;

    public function savedIds(array $options, Collection $formFields, Collection $optionFields, ?Carbon $sentAt): array
    {
        $ids = [];
        $parents = array_fill_keys(array_map(fn (array $option): string => self::key($option, 'parent_option_id'), $options), true);

        foreach ($options as $option) {
            $key = self::key($option);
            $formField = $formFields->get((int) $option['form_field_id']);

            if (isset($ids[$key]) || (int) ($option['option_id'] ?? 0) <= 0 || $formField === null || !$this->isManagedInTheApp($formField)) {
                continue;
            }

            $saved = $this->savedOption($option, $ids, $optionFields, $sentAt) ?? $this->addOption($option, $ids, isset($parents[$key]), $sentAt);

            if ($saved !== null) {
                $optionFields->put($saved->id, $saved);
                $ids[$key] = (int) $saved->id;
            }
        }

        return $ids;
    }

    public static function key(array $option, string $idName = 'option_id'): string
    {
        return (int) ($option['form_field_id'] ?? 0) . '|' . (int) ($option[$idName] ?? 0);
    }

    private function isManagedInTheApp(FormField $formField): bool
    {
        return BookingTypeEnum::isMobileSyncedId((int) $formField->booking_type_id)
            && in_array((int) $formField->field_type_id, FormFieldRules::OPTION_TYPES, true)
            && !$formField->isMobileOwned()
            && !$formField->isCustom();
    }

    private function savedOption(array $option, array $ids, Collection $optionFields, ?Carbon $sentAt): ?OptionField
    {
        $sameId = $optionFields->get((int) $option['option_id']);

        if ($sameId === null || (int) $sameId->form_field_id !== (int) $option['form_field_id']) {
            return $this->optionWithAnotherId($option, $ids);
        }

        $this->followItsName($sameId, $this->nameOf($option), $sentAt);

        return $sameId;
    }

    private function followItsName(OptionField $saved, ?string $name, ?Carbon $sentAt): void
    {
        if ($name === null || $name === $saved->name || $sentAt === null || ($saved->updated_at !== null && $sentAt->lt($saved->updated_at))) {
            return;
        }

        Log::info("AppOptionService: option {$saved->id} of form field {$saved->form_field_id} was renamed in the app: '{$saved->name}' is now '{$name}'.");

        OptionField::withoutTimestamps(fn (): bool => $saved->forceFill(['name' => $name, 'updated_at' => $sentAt])->save());
    }

    private function optionWithAnotherId(array $option, array $ids): ?OptionField
    {
        return OptionField::query()
            ->where('id', '>=', OptionField::WEB_CREATED_FLOOR)
            ->where('form_field_id', (int) $option['form_field_id'])
            ->where('option_field_id', $this->parentId($option, $ids))
            ->where('name', (string) $this->nameOf($option))
            ->orderBy('id')
            ->first();
    }

    private function addOption(array $option, array $ids, bool $hasChildren, ?Carbon $sentAt): ?OptionField
    {
        $name = $this->nameOf($option);

        if ($name === null) {
            return null;
        }

        $formFieldId = (int) $option['form_field_id'];
        $parentId = $this->parentId($option, $ids);
        $sibling = OptionField::query()->where('form_field_id', $formFieldId)->where('option_field_id', $parentId)->orderBy('id')->first();
        $appId = (int) $option['option_id'];

        $added = new OptionField([
            'name' => $name,
            'form_field_id' => $formFieldId,
            'option_field_id' => $parentId,
            'field_type_id' => (FieldTypeEnum::tryFrom((int) ($option['field_type_id'] ?? 0)) ?? FieldTypeEnum::TEXT)->value,
            'has_category' => $hasChildren,
            'is_input' => ($option['value'] ?? null) !== null,
            'gender' => (int) ($sibling?->gender ?? 0),
            'payload_section_id' => (int) ($sibling?->payload_section_id ?? PayloadSectionEnum::SELECTS->value),
        ]);

        $added->id = $appId <= OptionField::MOBILE_SHARED_MAX && !OptionField::query()->whereKey($appId)->exists()
            ? $appId
            : OptionField::nextWebCreatedId();
        $added->created_at = $added->updated_at = $sentAt ?? now();

        try {
            $added->save();
        } catch (UniqueConstraintViolationException $e) {
            return OptionField::query()->whereKey($appId)->where('form_field_id', $formFieldId)->first() ?? $this->optionWithAnotherId($option, $ids) ?? throw $e;
        }

        if ($parentId !== null) {
            OptionField::query()->whereKey($parentId)->where('has_category', false)->toBase()->update(['has_category' => true]);
        }

        Log::info("AppOptionService: option {$added->id} '{$name}' of form field {$formFieldId} was added in the app (its id there is {$appId}).");

        return $added;
    }

    private function parentId(array $option, array $ids): ?int
    {
        return $ids[self::key($option, 'parent_option_id')] ?? null;
    }

    private function nameOf(array $option): ?string
    {
        $name = is_string($option['display_name'] ?? null) ? trim($option['display_name']) : '';

        return $name === '' || mb_strlen($name) > self::NAME_MAX_LENGTH ? null : $name;
    }
}
