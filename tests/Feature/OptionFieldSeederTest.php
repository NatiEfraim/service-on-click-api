<?php

namespace Tests\Feature;

use App\Models\OptionField;
use Database\Seeders\ProdSeeders\OptionFieldSeeder;

/**
 * The options of the camp forms: seeded once with the ids of the mobile app, and from then on managed in the app. ProdSeeder runs on every
 * deploy, so a second run must not bring back a name, an option or a flag the app has changed since.
 */
class OptionFieldSeederTest extends ManagementTestCase
{
    /** Field => id of its אחר: the lists of 86 "סוג תקלה" of a construction booking. */
    private const OTHER_FAULTS = [89 => 363, 90 => 364, 91 => 365, 92 => 366];

    private function campOptions(): array
    {
        return OptionField::query()->where('id', '<=', OptionField::MOBILE_SHARED_MAX)->orderBy('id')->get()->map->getAttributes()->all();
    }

    private function otherFaults(): array
    {
        return OptionField::query()->whereIn('form_field_id', array_keys(self::OTHER_FAULTS))->where('name', 'אחר')->orderBy('form_field_id')->pluck('id', 'form_field_id')->map(fn ($id): int => (int) $id)->all();
    }

    public function test_every_fault_list_ends_with_other_and_no_older_id_moves(): void
    {
        $this->assertSame(self::OTHER_FAULTS, $this->otherFaults());

        foreach (self::OTHER_FAULTS as $formFieldId => $optionId) {
            $this->assertSame($optionId, (int) OptionField::where('form_field_id', $formFieldId)->max('id'), 'the last one of its list');
        }

        // The ids the app sends: the first and the last fault, the first and the last transportation option, the department options.
        foreach ([214 => 89, 233 => 92, 234 => 93, 350 => 105, 351 => 106, 362 => 107] as $optionId => $formFieldId) {
            $this->assertSame($formFieldId, (int) OptionField::findOrFail($optionId)->form_field_id, "option {$optionId}");
        }

        $this->assertSame(range(1, 366), array_map(fn (array $option): int => (int) $option['id'], $this->campOptions()));
    }

    public function test_a_second_run_leaves_what_the_app_changed_as_it_is(): void
    {
        OptionField::findOrFail(226)->update(['name' => 'אין חימום']);
        OptionField::findOrFail(227)->update(['has_category' => true]);
        OptionField::findOrFail(215)->delete();
        (new OptionField(['name' => 'בקירור', 'form_field_id' => 91, 'field_type_id' => 2, 'option_field_id' => 227]))->forceFill(['id' => 367])->save();

        $before = $this->campOptions();
        $this->seed(OptionFieldSeeder::class);

        $this->assertSame($before, $this->campOptions());
    }

    public function test_other_is_added_only_where_it_is_missing(): void
    {
        OptionField::query()->whereKey([363, 365])->delete();
        (new OptionField(['name' => 'רעש חזק', 'form_field_id' => 91, 'field_type_id' => 2]))->forceFill(['id' => 363])->save();

        $this->seed(OptionFieldSeeder::class);

        $this->assertSame([89 => 367, 90 => 364, 91 => 365, 92 => 366], $this->otherFaults(), 'the usual id, or the next free one when the app has used it');
        $this->assertSame('רעש חזק', OptionField::findOrFail(363)->name);
    }
}
