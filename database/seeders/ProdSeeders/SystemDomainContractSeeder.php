<?php

namespace Database\Seeders\ProdSeeders;

use App\Enums\BookingTypeEnum;
use App\Enums\FormFieldEnum;
use App\Enums\SystemDomainEnum;
use App\Models\FormField;
use App\Models\OptionField;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SystemDomainContractSeeder extends Seeder
{
    public function run(): void
    {
        $this->assertLateFieldsPinned();

        foreach (SystemDomainEnum::cases() as $domain) {
            $typeIds = $domain->bookingTypeIds();

            if ($typeIds === []) {
                continue;
            }

            $this->assertFieldsInBlock($domain, $typeIds);
            $this->assertOptionsInBlock($domain, $typeIds);
            $this->assertSystemReferencesInBlock($domain, $typeIds);
        }

        $this->assertStatusPairsStayInTheirSystem();
        $this->assertRolePairsStayInTheirSystem();
    }

    private function assertLateFieldsPinned(): void
    {
        $handlerFields = [
            106 => 'vice_approver_handler_out_unit_food_booking',
            107 => 'vice_approver_handler_transportation_booking',
        ];

        foreach ($handlerFields + [FormField::IN_UNIT_SUPPLY_ADDRESS_ID => FormFieldEnum::IN_UNIT_SUPPLY_ADDRESS->getFormFieldName()] as $id => $fieldName) {
            $found = FormField::query()->find($id)?->field_name;

            if ($found !== $fieldName) {
                $this->violation("form field {$id} must be '{$fieldName}', found " . ($found === null ? 'nothing' : "'{$found}'"));
            }
        }

        $optionIds = OptionField::query()->whereIn('form_field_id', array_keys($handlerFields))->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($optionIds !== range(351, 362)) {
            $this->violation('the options of fields 106/107 must be exactly ids 351-362, found [' . implode(', ', $optionIds) . ']');
        }
    }

    private function assertFieldsInBlock(SystemDomainEnum $domain, array $typeIds): void
    {
        [$floor, $ceiling] = $domain->fieldRange();

        $strays = FormField::query()
            ->whereIn('booking_type_id', $typeIds)
            ->where(fn ($q) => $q->where('id', '<', $floor)->orWhere('id', '>', $ceiling))
            ->where('id', '<', FormField::WEB_CREATED_FLOOR)
            ->get(['id', 'booking_type_id', 'field_name']);

        foreach ($strays as $field) {
            $this->violation("field '{$field->field_name}' (type {$field->booking_type_id}) sits at id {$field->id}, outside the {$domain->value} block {$floor}-{$ceiling}");
        }
    }

    private function assertOptionsInBlock(SystemDomainEnum $domain, array $typeIds): void
    {
        [$floor, $ceiling] = $domain->optionRange();

        $strays = OptionField::query()
            ->join('form_fields', 'form_fields.id', '=', 'option_fields.form_field_id')
            ->whereIn('form_fields.booking_type_id', $typeIds)
            ->where(fn ($q) => $q->where('option_fields.id', '<', $floor)->orWhere('option_fields.id', '>', $ceiling))
            ->where('option_fields.id', '<', OptionField::WEB_CREATED_FLOOR)
            ->get(['option_fields.id', 'option_fields.name', 'form_fields.booking_type_id']);

        foreach ($strays as $option) {
            $this->violation("option '{$option->name}' (type {$option->booking_type_id}) sits at id {$option->id}, outside the {$domain->value} block {$floor}-{$ceiling}");
        }
    }

    private function assertSystemReferencesInBlock(SystemDomainEnum $domain, array $typeIds): void
    {
        [$floor, $ceiling] = $domain->systemReferenceRange();

        $strays = DB::table('system_references')
            ->whereIn('booking_type_id', $typeIds)
            ->where(fn ($q) => $q->where('id', '<', $floor)->orWhere('id', '>', $ceiling))
            ->get(['id', 'name', 'booking_type_id']);

        foreach ($strays as $reference) {
            $this->violation("system reference '{$reference->name}' (type {$reference->booking_type_id}) sits at id {$reference->id}, outside the {$domain->value} block {$floor}-{$ceiling}");
        }
    }

    private function assertStatusPairsStayInTheirSystem(): void
    {
        foreach ([SystemDomainEnum::INFOSEC, SystemDomainEnum::ICT] as $domain) {
            [$floor, $ceiling] = $domain->statusRange();
            $typeIds = $domain->bookingTypeIds();

            $strays = DB::table('booking_type_has_statuses')
                ->whereBetween('status_id', [$floor, $ceiling])
                ->when($typeIds !== [], fn ($q) => $q->whereNotIn('booking_type_id', $typeIds))
                ->get(['status_id', 'booking_type_id']);

            foreach ($strays as $pair) {
                $this->violation("status {$pair->status_id} belongs to the {$domain->value} block {$floor}-{$ceiling} but is linked to booking type {$pair->booking_type_id}");
            }
        }
    }

    private function assertRolePairsStayInTheirSystem(): void
    {
        $gateTypeIds = BookingTypeEnum::infosecGatedIds();

        foreach ([SystemDomainEnum::INFOSEC, SystemDomainEnum::ICT] as $domain) {
            [$floor, $ceiling] = $domain->roleRange();
            $typeIds = $domain->bookingTypeIds();
            $allowed = $domain === SystemDomainEnum::INFOSEC ? [...$typeIds, ...$gateTypeIds] : $typeIds;

            $strays = DB::table('booking_type_has_roles')
                ->whereBetween('role_id', [$floor, $ceiling])
                ->when($allowed !== [], fn ($q) => $q->whereNotIn('booking_type_id', $allowed))
                ->get(['role_id', 'booking_type_id']);

            foreach ($strays as $pair) {
                $this->violation("role {$pair->role_id} belongs to the {$domain->value} block {$floor}-{$ceiling} but is linked to booking type {$pair->booking_type_id}");
            }
        }
    }

    private function violation(string $message): never
    {
        throw new \RuntimeException(
            "SystemDomainContractSeeder: {$message} - each system owns its id blocks and the mobile files resolve the camp ids one-to-one; "
            . 'renumber per docs/frontend-system-domains-guide.md before seeding.'
        );
    }
}
