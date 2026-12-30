<?php

namespace Tests\Feature;

use App\Http\Resources\RequesterFormResource;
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
            $listed = OptionField::listed(OptionField::where('form_field_id', $formFieldId)->get());
            $this->assertSame($optionId, (int) $listed->last()->id, 'the last one of its list');
            $this->assertSame($listed->slice(0, -1)->pluck('id')->sort()->values()->all(), $listed->slice(0, -1)->pluck('id')->values()->all());
        }

        // The ids the app sends: the first and the last fault, the first and the last transportation option, the department options.
        foreach ([214 => 89, 233 => 92, 234 => 93, 350 => 105, 351 => 106, 362 => 107] as $optionId => $formFieldId) {
            $this->assertSame($formFieldId, (int) OptionField::findOrFail($optionId)->form_field_id, "option {$optionId}");
        }

        $this->assertSame(range(1, 368), array_map(fn (array $option): int => (int) $option['id'], $this->campOptions()));
    }

    public function test_a_second_run_leaves_what_the_app_changed_as_it_is(): void
    {
        OptionField::findOrFail(226)->update(['name' => 'אין חימום']);
        OptionField::findOrFail(227)->update(['has_category' => true]);
        OptionField::findOrFail(215)->delete();
        (new OptionField(['name' => 'בקירור', 'form_field_id' => 91, 'field_type_id' => 2, 'option_field_id' => 227]))->forceFill(['id' => 369])->save();

        $before = $this->campOptions();
        $this->seed(OptionFieldSeeder::class);

        $this->assertSame($before, $this->campOptions());
    }

    public function test_other_is_added_only_where_it_is_missing(): void
    {
        OptionField::query()->whereKey([363, 365])->delete();
        (new OptionField(['name' => 'רעש חזק', 'form_field_id' => 91, 'field_type_id' => 2]))->forceFill(['id' => 363])->save();

        $this->seed(OptionFieldSeeder::class);

        $this->assertSame([89 => 369, 90 => 364, 91 => 365, 92 => 366], $this->otherFaults(), 'the usual id, or the next free one when the app has used it');
        $this->assertSame('רעש חזק', OptionField::findOrFail(363)->name);
    }

    public function test_the_two_added_plumbing_faults_have_the_ids_of_the_app_and_are_added_once(): void
    {
        $added = fn (): array => OptionField::query()->where('form_field_id', 92)->where('id', '>', 366)->orderBy('id')->pluck('name', 'id')->all();
        $expected = [367 => 'החלפת מתקן נייר טואלט', 368 => 'סתימה בכיור'];
        $this->assertSame($expected, $added());

        OptionField::query()->whereKey(array_keys($expected))->delete();
        $this->seed(OptionFieldSeeder::class);
        $this->seed(OptionFieldSeeder::class);

        $this->assertSame($expected, $added());
    }

    public function test_the_forms_and_the_settings_show_other_last(): void
    {
        $form = RequesterFormResource::optionTree(OptionField::query()->where('form_field_id', 92)->with('fieldType')->get());
        $this->assertSame([367, 368, 366], array_slice(array_column($form, 'id'), -3));

        $settings = $this->actingAsPersonalNumber(self::SUPER_ADMIN)->getJson('/api/bookings-approver-management/settings/1/13')->assertOk()->json('data.options');
        $plumbing = array_column(array_filter($settings, fn (array $option): bool => $option['form_field_id'] === 92), 'id');
        $this->assertSame([367, 368, 366], array_slice($plumbing, -3));
    }
}
