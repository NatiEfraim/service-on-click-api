<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-22: a person's unit linked to Vatican (units.vatican_id) is Vatican's and stays as it is; the super admin puts in
 * another unit only a person whose unit Vatican does not know, and only into a unit of the system. The new-user lookup
 * names the unit Vatican gives, found here by its Vatican id or its name.
 * 2026-12-28: and only into a unit that is ready for people - see NewUserFromVaticanTest.
 * 2026-12-30: the unit of somebody Vatican does not know was typed here, so it can be changed - see PersonAddedByHandTest.
 */
class UserUnitFromVaticanTest extends ManagementTestCase
{
    private const SUPER = '/api/bookings-super-admin-management';

    private int $vaticanOnlyId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.vatican.url' => 'http://vatican.test', 'services.vatican.token' => 'vatican-secret']);

        // H is linked to Vatican, N is a unit of ours Vatican does not know, and one unit is only on Vatican's list.
        Unit::query()->where('id', 1)->update(['vatican_id' => '9001', 'vatican_name' => 'חט"ל 99']);
        $this->vaticanOnlyId = (int) Unit::create(['name' => '', 'vatican_id' => '87', 'vatican_name' => 'אג"ת 87', 'in_system' => false, 'is_exported' => true, 'is_deleted' => false])->id;
        $this->readyUnits(1, 2, 3);
    }

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function moveTo(User $user, int $unitId)
    {
        return $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/users/{$user->uuid}/unit", ['unit_id' => $unitId, 'department_id' => null]);
    }

    public function test_a_person_row_says_whether_the_unit_is_vaticans(): void
    {
        User::factory()->create(['personal_number' => '7700010', 'unit_id' => 2]);

        $this->assertTrue($this->as(self::SUPER_ADMIN)->getJson('/api/users/' . self::PLAIN_USER)->assertOk()->json('data.0.is_unit_from_vatican'));
        $this->assertFalse($this->as(self::SUPER_ADMIN)->getJson('/api/users/7700010')->assertOk()->json('data.0.is_unit_from_vatican'));
    }

    public function test_a_unit_from_vatican_stays_and_a_unit_vatican_does_not_know_is_changed_into_a_unit_of_the_system(): void
    {
        $inVatican = User::where('personal_number', self::PLAIN_USER)->firstOrFail();

        $this->moveTo($inVatican, 2)->assertUnprocessable()->assertJsonPath('message', 'היחידה מגיעה מ־Vatican ואינה ניתנת לעריכה');
        $this->assertSame(1, (int) $inVatican->fresh()->unit_id);
        $this->assertSame(1, AuditLog::where(['action' => 'user.unit.change', 'result' => 'denied', 'reason' => 'unit_from_vatican'])->count());

        // The same unit again (with a department) is no move.
        $this->moveTo($inVatican, 1)->assertOk();

        $elsewhere = User::factory()->create(['personal_number' => '7700011', 'unit_id' => 2]);

        $this->moveTo($elsewhere, $this->vaticanOnlyId)->assertUnprocessable()
            ->assertJsonPath('message', 'היחידה עדיין לא במערכת: יש להוסיף אותה תחילה במסך יחידות ומחלקות');
        $this->assertSame(2, (int) $elsewhere->fresh()->unit_id);

        $this->moveTo($elsewhere, 3)->assertOk()->assertJsonPath('data.unit_id', 3);
    }

    public function test_the_new_user_lookup_names_the_unit_vatican_gives(): void
    {
        $answers = [
            '7700020' => ['value' => '87', 'name' => 'אג"ת 87'],
            // No id, and gershayim instead of a plain quote: found by its name.
            '7700021' => 'חט״ל 99',
            '7700022' => ['value' => '555', 'name' => 'יחידה שאינה ברשימה'],
        ];

        Http::fake(function (Request $request) use ($answers) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $number = basename($path);

            return match (true) {
                $path === '/api/systems/login' => Http::response(['access_token' => 'vatican-token']),
                isset($answers[$number]) => Http::response([['personalNumber' => $number, 'firstName' => 'דנה', 'surname' => 'כהן', 'unit' => $answers[$number]]]),
                default => Http::response(['message' => 'not found'], 404),
            };
        });

        $lookup = fn (string $number) => $this->as(self::SUPER_ADMIN)->getJson('/api/users/lookup-vatican?personal_number=' . $number)->assertOk()->json('data.system_unit');

        $this->assertSame(['id' => $this->vaticanOnlyId, 'name' => 'אג"ת 87', 'vatican_id' => '87', 'vatican_name' => 'אג"ת 87', 'in_system' => false], $lookup('7700020'));
        $this->assertSame([1, true], [$lookup('7700021')['id'], $lookup('7700021')['in_system']]);
        $this->assertNull($lookup('7700022'));
    }
}
