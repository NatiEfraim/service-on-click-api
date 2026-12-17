<?php

namespace Tests\Feature;

use App\Enums\BookingTypeEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\HttpStatusCodeEnum;
use App\Exceptions\DomainError;
use App\Http\Requests\UpdateFormFieldOptionRequest;
use App\Models\FormField;
use App\Models\OptionField;
use App\Services\BookingSuperAdminManagementService;

class OptionTreeOwnershipAuditTest extends ManagementTestCase
{
    private function field(): FormField
    {
        return FormField::query()->where('booking_type_id', BookingTypeEnum::SOFTWARE_INSTALL_BOOKING->getBookingTypeId())
            ->where('field_name', 'software_name')->firstOrFail();
    }

    private function option(int $field, ?int $parent = null): OptionField
    {
        $option = new OptionField(['name' => 'Audit option', 'form_field_id' => $field,
            'field_type_id' => FieldTypeEnum::SELECT->value, 'has_category' => true,
            'option_field_id' => $parent, 'is_active' => true]);
        $option->id = OptionField::nextWebCreatedId();
        $option->save();
        return $option;
    }

    public function test_both_recursive_services_reject_foreign_rows_before_mutation(): void
    {
        $field = $this->field();
        $own = $this->option($field->id);
        $foreign = OptionField::query()->where('form_field_id', '!=', $field->id)->firstOrFail();
        $before = $foreign->getAttributes();
        foreach (['updateOptions', 'updateSelectOptions'] as $method) {
            $nodes = [
                ['option_id' => $own->id, 'option_name' => 'Changed', 'has_category' => false],
                ['option_id' => $foreign->id, 'option_name' => 'Stolen', 'has_category' => false],
            ];
            try {
                app(BookingSuperAdminManagementService::class)->$method($field->id, $nodes);
                $this->fail('Foreign option accepted by ' . $method);
            } catch (DomainError $e) {
                $this->assertSame(422, $e->status);
            }
            $this->assertSame('Audit option', $own->fresh()->name);
            $this->assertSame($before, $foreign->fresh()->getAttributes());
        }
    }

    public function test_request_checks_leaf_ownership_later_siblings_and_nested_children(): void
    {
        $field = $this->field();
        $own = $this->option($field->id);
        $foreign = OptionField::query()->where('form_field_id', '!=', $field->id)->firstOrFail();
        $leaf = ['option_name' => 'Leaf', 'has_category' => false];
        $bad = $leaf + ['option_id' => $foreign->id];
        $validator = new \ReflectionMethod(UpdateFormFieldOptionRequest::class, 'validateSelectOptionsRecursive');
        $request = new UpdateFormFieldOptionRequest();
        foreach ([[$bad], [$leaf, $bad], [
            ['option_id' => $own->id, 'has_category' => true, 'option_fields' => [$leaf, $bad]],
        ], [$leaf + ['parent_option_id' => $foreign->id]]] as $nodes) {
            $this->assertFalse($validator->invoke($request, $field->id, $nodes, [FieldTypeEnum::SELECT->value]));
        }
        $this->assertTrue($validator->invoke($request, $field->id, [$leaf, $leaf], []));
    }

    public function test_owned_subtrees_can_move_and_new_children_can_be_created(): void
    {
        $field = $this->field();
        $first = $this->option($field->id);
        $second = $this->option($field->id);
        $child = $this->option($field->id, $first->id);
        $result = app(BookingSuperAdminManagementService::class)->updateOptions($field->id, [[
            'option_id' => $second->id, 'option_name' => 'Parent', 'has_category' => true,
            'option_fields' => [
                ['option_id' => $child->id, 'option_name' => 'Moved', 'has_category' => false],
                ['option_name' => 'New child', 'has_category' => false],
            ],
        ]]);
        $this->assertSame(HttpStatusCodeEnum::OK, $result);
        $this->assertSame((int) $second->id, (int) $child->fresh()->option_field_id);
        $this->assertDatabaseHas('option_fields', ['form_field_id' => $field->id,
            'option_field_id' => $second->id, 'name' => 'New child']);
    }

    public function test_both_paths_reject_foreign_parent_references_and_nested_ids(): void
    {
        $field = $this->field();
        $own = $this->option($field->id);
        $foreign = OptionField::query()->where('form_field_id', '!=', $field->id)->firstOrFail();
        foreach (['updateOptions', 'updateSelectOptions'] as $method) {
            foreach ([
                [['option_name' => 'New', 'has_category' => false, 'parent_option_id' => $foreign->id]],
                [['option_id' => $own->id, 'has_category' => true, 'option_fields' => [
                    ['option_id' => $foreign->id, 'option_name' => 'Nested', 'has_category' => false],
                ]]],
            ] as $nodes) {
                try {
                    app(BookingSuperAdminManagementService::class)->$method($field->id, $nodes);
                    $this->fail('Foreign reference accepted');
                } catch (DomainError $e) {
                    $this->assertSame(422, $e->status);
                }
            }
        }
    }
}
