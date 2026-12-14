<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Booking;
use App\Support\AccessScope;
use App\Support\ViewAs;

class DomainViewAsTest extends ManagementTestCase
{
    private const ME = '/api/bookings-approver-management/me';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.view_as.enabled' => true]);
    }

    private function as(string $number): static
    {
        $this->app['auth']->forgetGuards();
        return $this->actingAsPersonalNumber($number);
    }

    private function viewing(string $role, array $types): array
    {
        return [ViewAs::HEADER => 'role=' . $role . ';types=' . implode(',', $types)];
    }

    public function test_domain_commanders_can_preview_only_their_system(): void
    {
        foreach ([['1000060', RoleEnum::ADMIN_ICT], ['1000061', RoleEnum::ADMIN_INFOSEC]] as [$number, $role]) {
            $person = $this->createPerson($number, $role);
            $me = $this->as($number)->getJson(self::ME)->assertOk()->json('data');
            $this->assertNotEmpty($me['view_as_options']);
            $ownTypes = (new AccessScope($person))->commandedBookingTypeIds();
            foreach ($me['view_as_options'] as $option) {
                $this->assertSame([], array_diff($option['types'], $ownTypes));
                $this->assertNotContains($option['role'], ['super_admin', 'admin', 'approver']);
            }
            $this->as($number)->getJson(self::ME, $this->viewing($role->toSpatieRoleName(), [$ownTypes[0]]))
                ->assertOk()->assertJsonPath('data.view_as.role', $role->toSpatieRoleName());
        }
    }

    public function test_infosec_owner_can_preview_coordinator_but_not_a_commander_or_another_domain(): void
    {
        $this->createDomainPeople();
        $me = $this->as(self::INFOSEC_OFFICER)->getJson(self::ME)->assertOk()->json('data');
        $options = collect($me['view_as_options'])->keyBy('role');
        $this->assertArrayHasKey('infosec_officer', $options->all());
        $this->assertSame([14], $options['interview_coordinator']['types']);
        $this->as(self::INFOSEC_OFFICER)->getJson(self::ME, $this->viewing('interview_coordinator', [14]))
            ->assertOk()->assertJsonPath('data.permissions', ['interview_coordinator_14']);
        $this->as(self::INFOSEC_OFFICER)->getJson(self::ME, $this->viewing('admin_infosec', [14]))
            ->assertForbidden()->assertJsonPath('code', ViewAs::INVALID);
        $this->as(self::INFOSEC_OFFICER)->getJson(self::ME, $this->viewing('interview_coordinator', [1]))->assertForbidden();
        $booking = Booking::query()->firstOrFail();
        $this->as(self::INFOSEC_OFFICER)->postJson('/api/bookings-approver-management/bookings/' . $booking->uuid . '/status',
            ['status_id' => 5], $this->viewing('interview_coordinator', [14]))->assertStatus(423);
        $this->as(self::INFOSEC_OFFICER)->getJson(self::ME)->assertOk()->assertJsonMissingPath('data.view_as');
    }

    public function test_ict_desk_and_interview_staff_can_narrow_their_existing_role(): void
    {
        foreach ([['1000062', RoleEnum::VICE_APPROVER, 'vice_approver', 20], ['1000063', RoleEnum::INTERVIEW_COORDINATOR, 'interview_coordinator', 14]] as [$number, $role, $name, $type]) {
            $this->createPerson($number, $role);
            $me = $this->as($number)->getJson(self::ME)->assertOk()->json('data');
            $options = collect($me['view_as_options'])->keyBy('role');
            $this->assertArrayHasKey($name, $options->all());
            $this->assertContains($type, $options[$name]['types']);
            $this->as($number)->getJson(self::ME, $this->viewing($name, [$type]))
                ->assertOk()->assertJsonPath('data.permissions', [$name . '_' . $type]);
            $this->as($number)->getJson(self::ME, $this->viewing('admin_ict', [20]))->assertForbidden();
        }
    }
}
