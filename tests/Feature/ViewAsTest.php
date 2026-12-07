<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Booking;
use App\Models\User;
use App\Support\ViewAs;
use Illuminate\Support\Facades\DB;

/**
 * "תצוגה כ..." - a commander looks at the site as one of the people under them. It only narrows, it is worked out
 * again on every request from their real permissions, and it writes nothing: the way back is simply to stop
 * sending the header. Nothing may be saved while it is on.
 */
class ViewAsTest extends ManagementTestCase
{
    private const ME = '/api/bookings-approver-management/me';
    private const BOOKINGS = '/api/bookings-approver-management/bookings';

    /** A real approver of the car booking alone - the person the view is supposed to look exactly like. */
    private const REAL_CAR_APPROVER = '1000050';

    protected function setUp(): void
    {
        parent::setUp();

        // The feature is off unless an environment turns it on. Everything below is about what it does when it is
        // on; the last section is about what an environment that leaves it off answers.
        config(['services.view_as.enabled' => true]);
    }

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    /** @return array<string, string> */
    private function viewing(string $role, array $typeIds): array
    {
        return [ViewAs::HEADER => "role={$role};types=" . implode(',', $typeIds)];
    }

    private function carApprover(): User
    {
        $user = User::factory()->create(['personal_number' => self::REAL_CAR_APPROVER, 'unit_id' => 1]);
        $user->assignRole(RoleEnum::APPROVER->value);
        $user->givePermissionTo('approver_1');

        return $user;
    }

    /** The rows of the permission tables, to prove a view never writes one. */
    private function permissionTables(): array
    {
        return [
            DB::table('model_has_roles')->orderBy('role_id')->orderBy('model_id')->get()->toJson(),
            DB::table('model_has_permissions')->orderBy('permission_id')->orderBy('model_id')->get()->toJson(),
        ];
    }

    //----------------------------- Looking through a role -------------------//

    public function test_the_super_admin_looking_as_a_car_approver_holds_exactly_that(): void
    {
        $me = $this->as(self::SUPER_ADMIN)->getJson(self::ME, $this->viewing('approver', [1]))->assertOk()->json('data');

        $this->assertSame(['approver_1'], $me['permissions']);
        $this->assertFalse($me['is_super_admin']);
        $this->assertFalse($me['is_admin']);
        $this->assertSame([1], $me['managed_booking_types']);

        // The way back is on the screen even now, and so is the offer of another role.
        $this->assertSame('approver', $me['view_as']['role']);
        $this->assertSame('מפקד תחום', $me['view_as']['role_label']);
        $this->assertSame([1], $me['view_as']['types']);
        $this->assertTrue($me['view_as']['real_user']['is_super_admin']);
        $this->assertNotSame([], $me['view_as_options'], 'the real powers still say what may be looked at');
    }

    public function test_it_looks_the_same_as_a_real_person_with_those_permissions(): void
    {
        $this->carApprover();

        $real = $this->as(self::REAL_CAR_APPROVER)->getJson(self::ME)->assertOk()->json('data');
        $viewed = $this->as(self::SUPER_ADMIN)->getJson(self::ME, $this->viewing('approver', [1]))->assertOk()->json('data');

        foreach (['permissions', 'capabilities', 'is_super_admin', 'is_admin', 'is_handler_only', 'managed_booking_types', 'dashboard_booking_types'] as $field) {
            $this->assertSame($real[$field], $viewed[$field], "{$field} is what the real approver sees");
        }

        // And the lists agree too, not only the flags.
        $realRows = $this->as(self::REAL_CAR_APPROVER)->getJson(self::BOOKINGS)->assertOk()->json('data');
        $viewedRows = $this->as(self::SUPER_ADMIN)->getJson(self::BOOKINGS, $this->viewing('approver', [1]))->assertOk()->json('data');

        $serials = fn (array $rows): array => collect($rows)->pluck('serial_number')->sort()->values()->all();
        $this->assertSame($serials($realRows), $serials($viewedRows));
    }

    public function test_the_list_narrows_to_the_types_being_looked_at(): void
    {
        $all = $this->as(self::SUPER_ADMIN)->getJson(self::BOOKINGS)->assertOk()->json('data');
        $carOnly = $this->as(self::SUPER_ADMIN)->getJson(self::BOOKINGS, $this->viewing('approver', [1]))->assertOk()->json('data');

        $this->assertNotSame([], $all, 'the super admin sees bookings of every type');
        $this->assertSame([1], collect($carOnly)->pluck('booking_type_id')->unique()->values()->all());
        $this->assertLessThan(count($all), count($carOnly));
    }

    //----------------------------- Who may look as whom ---------------------//

    public function test_the_camp_commander_is_offered_the_roles_of_the_camp_on_its_nine_types(): void
    {
        $options = collect($this->as(self::ADMIN)->getJson(self::ME)->assertOk()->json('data.view_as_options'))->keyBy('role');

        // In the order the roles are declared, so the screen always lists them the same way.
        $this->assertSame(
            ['approver', 'vice_approver', 'user', 'transportation_control_officer', 'out_unit_food_control_officer'],
            $options->keys()->all(),
            'the roles of the camp, and no commander among them',
        );

        $this->assertSame([1, 2, 3, 4, 5, 8, 10, 11, 13], $options['approver']['types'], 'the nine types of the camp');
        $this->assertSame('מפקד תחום', $options['approver']['label']);
    }

    public function test_a_commander_is_refused_a_role_or_a_type_that_is_not_theirs(): void
    {
        // The camp commander does not become the super admin, and does not reach a ביטחון מידע type.
        $this->as(self::ADMIN)->getJson(self::ME, $this->viewing('super_admin', [1]))
            ->assertForbidden()->assertJsonPath('code', ViewAs::INVALID);

        $this->as(self::ADMIN)->getJson(self::ME, $this->viewing('approver', [14]))
            ->assertForbidden()->assertJsonPath('code', ViewAs::INVALID);

        // And nothing was narrowed on the way: the next request is the commander again.
        $this->assertTrue($this->as(self::ADMIN)->getJson(self::ME)->assertOk()->json('data.is_admin'));
    }

    public function test_somebody_who_commands_nothing_is_offered_nothing(): void
    {
        $this->assertSame([], $this->as(self::APPROVER)->getJson(self::ME)->assertOk()->json('data.view_as_options'));

        $this->as(self::APPROVER)->getJson(self::ME, $this->viewing('user', [1]))
            ->assertForbidden()->assertJsonPath('code', ViewAs::INVALID);
    }

    public function test_a_header_that_is_not_a_view_is_refused(): void
    {
        foreach (['nonsense', 'role=approver', 'types=1', 'role=approver;types=', 'role=nobody;types=1', 'role=approver;types=0', 'role=approver;types=x'] as $header) {
            $this->as(self::SUPER_ADMIN)->getJson(self::ME, [ViewAs::HEADER => $header])
                ->assertStatus(400)
                ->assertJsonPath('code', ViewAs::INVALID);
        }
    }

    //----------------------------- Nothing may be saved ---------------------//

    public function test_a_save_is_locked_while_a_view_is_on_and_the_booking_does_not_move(): void
    {
        $booking = Booking::query()->where('booking_type_id', 1)->firstOrFail();
        $before = $booking->status_id;

        $this->as(self::SUPER_ADMIN)
            ->postJson(self::BOOKINGS . "/{$booking->uuid}/status", ['status_id' => 5, 'version' => $booking->version], $this->viewing('approver', [1]))
            ->assertStatus(423)
            ->assertJsonPath('code', ViewAs::READ_ONLY);

        $this->assertSame($before, $booking->fresh()->status_id, 'the booking stayed where it was');
    }

    public function test_a_read_that_happens_to_be_a_post_still_works(): void
    {
        // The blocked-dates impact check computes an answer and changes nothing, so the lock lets it by.
        $status = $this->as(self::SUPER_ADMIN)
            ->postJson('/api/bookings-approver-management/settings/references/1/impact', ['dates' => []], $this->viewing('approver', [1]))
            ->status();

        $this->assertNotSame(423, $status, 'a read is not a save, whatever verb it uses');
    }

    //----------------------------- The way back -----------------------------//

    public function test_the_same_request_without_the_header_is_the_commander_again(): void
    {
        $this->as(self::SUPER_ADMIN)->getJson(self::ME, $this->viewing('approver', [1]))->assertOk();

        $me = $this->as(self::SUPER_ADMIN)->getJson(self::ME)->assertOk()->json('data');

        $this->assertTrue($me['is_super_admin']);
        $this->assertArrayNotHasKey('view_as', $me, 'no view, so no banner');
    }

    public function test_a_commander_who_loses_the_role_mid_view_is_refused_at_once(): void
    {
        $this->as(self::ADMIN)->getJson(self::ME, $this->viewing('approver', [1]))->assertOk();

        User::where('personal_number', self::ADMIN)->firstOrFail()->syncPermissions([]);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $this->as(self::ADMIN)->getJson(self::ME, $this->viewing('approver', [1]))
            ->assertForbidden()->assertJsonPath('code', ViewAs::INVALID);
    }

    public function test_not_one_row_of_the_permission_tables_is_touched_by_any_of_it(): void
    {
        $before = $this->permissionTables();

        $this->as(self::SUPER_ADMIN)->getJson(self::ME, $this->viewing('approver', [1]))->assertOk();
        $this->as(self::SUPER_ADMIN)->getJson(self::BOOKINGS, $this->viewing('user', [1]))->assertOk();
        $this->as(self::ADMIN)->getJson(self::ME, $this->viewing('vice_approver', [1, 2]))->assertOk();
        $this->as(self::ADMIN)->getJson(self::ME, $this->viewing('super_admin', [1]))->assertForbidden();

        $this->assertSame($before, $this->permissionTables(), 'the real permissions are exactly as they were');
    }

    public function test_the_view_is_noted_once_in_the_audit_and_not_on_every_click(): void
    {
        $header = $this->viewing('approver', [1]);

        $this->as(self::SUPER_ADMIN)->getJson(self::ME, $header)->assertOk();
        $this->as(self::SUPER_ADMIN)->getJson(self::BOOKINGS, $header)->assertOk();
        $this->as(self::SUPER_ADMIN)->getJson(self::ME, $header)->assertOk();

        $rows = \App\Models\AuditLog::where('action', 'user.view_as')->get();

        $this->assertCount(1, $rows, 'one line for the view, not one per request');
        $this->assertSame(['role' => 'approver', 'role_label' => 'מפקד תחום', 'types' => [1]], $rows->first()->after);

        // Looking through a different role is a different view, and is written down too.
        $this->as(self::SUPER_ADMIN)->getJson(self::ME, $this->viewing('user', [1]))->assertOk();
        $this->assertSame(2, \App\Models\AuditLog::where('action', 'user.view_as')->count());
    }

    //----------------------------- Switched off (production) ----------------//

    /** An environment that says nothing about the feature does not have it - which is how production is set up. */
    private function switchedOff(): void
    {
        config(['services.view_as.enabled' => false]);
    }

    public function test_an_environment_that_says_nothing_offers_nothing(): void
    {
        $this->switchedOff();

        $me = $this->as(self::SUPER_ADMIN)->getJson(self::ME)->assertOk()->json('data');

        $this->assertSame([], $me['view_as_options'], 'the screen is told there is nothing to offer');
        $this->assertArrayNotHasKey('view_as', $me);
        $this->assertTrue($me['is_super_admin'], 'and the person is simply themselves');
    }

    public function test_the_header_is_ignored_rather_than_refused(): void
    {
        $this->switchedOff();

        $header = $this->viewing('approver', [1]);

        // Exactly what the same request answers without it - not a 400, not a 403.
        $plain = $this->as(self::SUPER_ADMIN)->getJson(self::ME)->assertOk()->json('data');
        $withHeader = $this->as(self::SUPER_ADMIN)->getJson(self::ME, $header)->assertOk()->json('data');

        $this->assertSame($plain['permissions'], $withHeader['permissions']);
        $this->assertSame($plain['is_super_admin'], $withHeader['is_super_admin']);
        $this->assertArrayNotHasKey('view_as', $withHeader);

        $plainRows = $this->as(self::SUPER_ADMIN)->getJson(self::BOOKINGS)->assertOk()->json('data');
        $headerRows = $this->as(self::SUPER_ADMIN)->getJson(self::BOOKINGS, $header)->assertOk()->json('data');

        $serials = fn (array $rows): array => collect($rows)->pluck('serial_number')->sort()->values()->all();
        $this->assertSame($serials($plainRows), $serials($headerRows), 'the same list, header or no header');
    }

    public function test_a_save_still_goes_through_with_the_header_on_a_closed_down_environment(): void
    {
        $this->switchedOff();

        $booking = Booking::query()->where('booking_type_id', 1)->firstOrFail();

        // No view is on, so nothing is locked: a tab left over from testing must not stop anybody working.
        $status = $this->as(self::SUPER_ADMIN)
            ->postJson(self::BOOKINGS . "/{$booking->uuid}/status", ['status_id' => 5, 'version' => $booking->version], $this->viewing('approver', [1]))
            ->status();

        $this->assertNotSame(423, $status);
    }

    public function test_nothing_is_written_to_the_audit_while_it_is_off(): void
    {
        $this->switchedOff();

        $this->as(self::SUPER_ADMIN)->getJson(self::ME, $this->viewing('approver', [1]))->assertOk();
        $this->as(self::ADMIN)->getJson(self::ME, $this->viewing('approver', [1]))->assertOk();

        $this->assertSame(0, \App\Models\AuditLog::where('action', 'user.view_as')->count());
    }

    //----------------------------- The one way in ---------------------------//

    public function test_no_code_builds_a_scope_around_the_single_point(): void
    {
        $built = [];

        foreach (['app', 'routes'] as $directory) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($directory)));

            foreach ($files as $file) {
                if ($file->isFile() && $file->getExtension() === 'php'
                    && str_contains((string) file_get_contents($file->getPathname()), 'new AccessScope(')
                    && !str_ends_with(str_replace('\\', '/', $file->getPathname()), 'Support/AccessScope.php')
                    && !str_ends_with(str_replace('\\', '/', $file->getPathname()), 'Middleware/ApplyViewAs.php')) {
                    $built[] = basename($file->getPathname());
                }
            }
        }

        $this->assertSame([], $built, 'these build a scope of their own and would keep the real powers: ' . implode(', ', $built));
    }
}
