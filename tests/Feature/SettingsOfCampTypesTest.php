<?php

namespace Tests\Feature;

use App\Enums\BookingTypeEnum;
use App\Enums\RoleEnum;
use App\Models\SystemReference;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The operation settings (system references) of the nine camp types (2026-12-22, his rule): whoever holds admin_X,
 * approver_X or vice_approver_X of the type changes them, in their own unit - the super admin as before. Nobody else.
 */
class SettingsOfCampTypesTest extends ManagementTestCase
{
    private const BASE = '/api/bookings-approver-management';

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function contactPhoneId(int $unitId = 1): int
    {
        return (int) SystemReference::where('name', 'contact_phone_car_booking')->where('unit_id', $unitId)->value('id');
    }

    /** PUT the car booking type's contact phone, as the settings screen saves it. */
    private function savePhone(string $personalNumber, string $phone): \Illuminate\Testing\TestResponse
    {
        return $this->as($personalNumber)->putJson(self::BASE . '/system-references', [
            'booking_type_id' => 1,
            'details_values' => [$this->contactPhoneId() => ['contact_phone' => $phone]],
        ]);
    }

    /** @return array<string, array{0: string}> */
    public static function runnersOfTheType(): array
    {
        return [
            'the camp commander (admin_1)' => [self::ADMIN],
            'the approver (approver_1)' => [self::APPROVER],
            'the vice approver (vice_approver_1)' => [self::VICE_APPROVER],
            'the super admin' => [self::SUPER_ADMIN],
        ];
    }

    #[DataProvider('runnersOfTheType')]
    public function test_whoever_runs_the_type_opens_and_saves_its_operation_settings(string $person): void
    {
        $this->as($person)->getJson(self::BASE . '/settings/1/1')->assertOk()->assertJsonPath('data.can_edit_references', true);

        $this->savePhone($person, '0507654321')->assertOk();

        $reference = SystemReference::find($this->contactPhoneId());
        $this->assertSame('0507654321', $reference->decodedValue()['contact_phone']);
        $this->assertFalse((bool) $reference->is_exported, 'the new value goes out in the next system references file');
    }

    public function test_a_vice_approver_of_another_type_or_another_unit_changes_nothing(): void
    {
        $other = $this->createPerson('1000120', RoleEnum::VICE_APPROVER);
        $other->syncPermissions(['vice_approver_2']);

        $this->as('1000120')->getJson(self::BASE . '/settings/1/1')->assertForbidden();
        $this->savePhone('1000120', '0501111111')->assertForbidden();

        $elsewhere = $this->createPerson('1000121', RoleEnum::VICE_APPROVER, ['unit_id' => 2]);
        $this->as('1000121')->getJson(self::BASE . '/settings/1/1')->assertForbidden();

        $this->assertNotSame('0501111111', SystemReference::find($this->contactPhoneId())->decodedValue()['contact_phone'] ?? null);
        $this->assertInstanceOf(User::class, $elsewhere);
    }

    public function test_a_plain_user_changes_nothing_and_the_super_admin_edits_only_their_own_units_rows(): void
    {
        $this->savePhone(self::PLAIN_USER, '0502222222')->assertForbidden();

        $this->as(self::SUPER_ADMIN)->getJson(self::BASE . '/settings/2/1')->assertOk()->assertJsonPath('data.can_edit_references', false);
    }

    public function test_the_ict_types_stay_closed_to_a_vice_approver(): void
    {
        $ict = (int) BookingTypeEnum::ictCases()[0]->getBookingTypeId();

        $this->as(self::VICE_APPROVER)->getJson(self::BASE . "/settings/1/{$ict}")->assertForbidden();
    }
}
