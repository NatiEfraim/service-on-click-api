<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use Database\Seeders\ProdSeeder;
use Database\Seeders\ProdSeeders\BookingTypeHasRoleSeeder;
use Database\Seeders\ProdSeeders\BookingTypeHasStatusSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DatabaseStructureTest extends ManagementTestCase
{
    /** booking_type_id => name - ids 1-13 are the mobile app's (exported bookings carry them); 14-26 are web only. */
    private const BOOKING_TYPES = [
        1 => 'car_booking',
        2 => 'car_maintenance_booking',
        3 => 'equipment_booking_male',
        4 => 'equipment_booking_female',
        5 => 'barber_booking',
        8 => 'transportation_booking',
        10 => 'out_unit_food_booking',
        11 => 'in_unit_food_booking',
        13 => 'construction_booking',
        14 => 'clearance_grant',
        15 => 'removable_media',
        16 => 'security_incident',
        20 => 'software_install',
        21 => 'printer_install',
        22 => 'email_fault',
        23 => 'user_rename',
        24 => 'user_open',
        25 => 'user_move',
        26 => 'network_folders',
    ];

    private const LEGACY_TYPE_IDS = [1, 2, 3, 4, 5, 8, 10, 11, 13];

    private const ICT_TYPE_IDS = [20, 21, 22, 23, 24, 25, 26];

    /** The ICT types whose requests may wait for ביטחון מידע before the desk queue. */
    private const GATED_ICT_TYPE_IDS = [24, 26];

    /** The permission prefixes each booking type has (= its roles in booking_type_has_roles). @return array<int, array<int, string>> */
    private function expectedPrefixes(): array
    {
        $expected = [];

        foreach (self::LEGACY_TYPE_IDS as $id) {
            $expected[$id] = ['admin_', 'approver_', 'vice_approver_', 'user_'];
        }

        // רמ"ד תו"ב (2026-12-31): role 9 on the types where the officer only follows the department; 8 and 10 have their own role and stage.
        foreach (array_diff(self::LEGACY_TYPE_IDS, [8, 10]) as $id) {
            $expected[$id][] = 'control_officer_';
        }

        $expected[5][] = 'barber_';
        $expected[8][] = 'transportation_control_officer_';
        $expected[10][] = 'out_unit_food_control_officer_';
        // The clearance grant has a route of its own: its requester, its owner, its coordinator and the commander of
        // ביטחון מידע - nothing of the approver chain, no plain user.
        $expected[14] = ['department_security_officer_', 'infosec_officer_', 'interview_coordinator_', 'admin_infosec_'];
        // 2026-12-03: every ביטחון מידע type also answers to its commander, as the תקשוב types do to theirs.
        $expected[15] = $expected[16] = ['user_', 'infosec_officer_', 'admin_infosec_'];

        // The ICT service desk route: the plain user submits, the representative (vice approver) works the queue, the commander owns it.
        foreach (self::ICT_TYPE_IDS as $id) {
            $expected[$id] = ['user_', 'vice_approver_', 'admin_ict_'];
        }

        // 2026-12-03: and on the gated ones, the ביטחון מידע officer stands before the queue.
        foreach (self::GATED_ICT_TYPE_IDS as $id) {
            $expected[$id][] = 'infosec_officer_';
        }

        return $expected;
    }

    public function test_the_roles_are_seeded_with_the_ids_of_the_role_enum(): void
    {
        $roles = DB::table('roles')->orderBy('id')->pluck('name', 'id')->all();

        // Ids 1-9 are shared with the mobile app; each web system owns a role block: ביטחון מידע 101-149, תקשוב 151-199.
        $this->assertSame([
            RoleEnum::SUPER_ADMIN->value => 'super_admin',
            RoleEnum::ADMIN->value => 'admin',
            RoleEnum::APPROVER->value => 'approver',
            RoleEnum::VICE_APPROVER->value => 'vice_approver',
            RoleEnum::USER->value => 'user',
            RoleEnum::TRANSPORTATION_CONTROL_OFFICER->value => 'transportation_control_officer',
            RoleEnum::OUT_UNIT_FOOD_CONTROL_OFFICER->value => 'out_unit_food_control_officer',
            RoleEnum::BARBER->value => 'barber',
            RoleEnum::CONTROL_OFFICER->value => 'control_officer',
            RoleEnum::INFOSEC_OFFICER->value => 'infosec_officer',
            RoleEnum::ADMIN_INFOSEC->value => 'admin_infosec',
            RoleEnum::DEPARTMENT_SECURITY_OFFICER->value => 'department_security_officer',
            RoleEnum::INTERVIEW_COORDINATOR->value => 'interview_coordinator',
            RoleEnum::ICT_HANDLER->value => 'ict_handler',
            RoleEnum::ADMIN_ICT->value => 'admin_ict',
        ], $roles);

        $this->assertSame(7, RoleEnum::OUT_UNIT_FOOD_CONTROL_OFFICER->value, 'shared with the mobile app - never renumber');
        $this->assertSame(8, RoleEnum::BARBER->value, 'shared with the mobile app - never renumber');
        $this->assertSame(9, RoleEnum::CONTROL_OFFICER->value, 'shared with the mobile app - never renumber');
        $this->assertSame(101, RoleEnum::INFOSEC_OFFICER->value, 'the ביטחון מידע role block starts at 101');
        $this->assertSame(151, RoleEnum::ICT_HANDLER->value, 'the תקשוב role block starts at 151');
        $this->assertSame(152, RoleEnum::ADMIN_ICT->value, 'the ICT desk commander lives in the תקשוב block');
        $this->assertSame(102, RoleEnum::ADMIN_INFOSEC->value, 'the ביטחון מידע commander lives in the ביטחון מידע block');
        $this->assertSame(['passport'], DB::table('roles')->distinct()->pluck('guard_name')->all());
    }

    public function test_the_booking_types_keep_their_ids(): void
    {
        $this->assertSame(
            self::BOOKING_TYPES,
            DB::table('booking_types')->orderBy('id')->pluck('name', 'id')->all()
        );
    }

    public function test_every_booking_type_has_exactly_the_permissions_of_its_roles(): void
    {
        $permissions = DB::table('permissions')->pluck('name')->all();
        $count = 0;

        foreach ($this->expectedPrefixes() as $bookingTypeId => $prefixes) {
            foreach ($prefixes as $prefix) {
                $this->assertContains($prefix . $bookingTypeId, $permissions);
                $count++;
            }
        }

        $this->assertSame(['barber_5'], array_values(array_filter($permissions, fn (string $name): bool => str_starts_with($name, 'barber_'))), 'only the barber type has a barber');
        $this->assertNotContains('user_14', $permissions, 'the clearance grant is submitted by its own role, not the plain user');
        $this->assertNotContains('admin_14', $permissions, 'nothing of the approver chain on a route type');
        $this->assertNotContains('ict_handler_20', $permissions, 'the old single-handler role of the ICT types is gone');
        $this->assertNotContains('infosec_officer_20', $permissions, 'the officer gates only the two types that need them');
        $this->assertNotContains('control_officer_8', $permissions, 'transportation has the role with a stage');
        $this->assertNotContains('control_officer_10', $permissions, 'and so has the food of outside');
        $this->assertSame(79, $count);
        $this->assertCount($count, $permissions);
    }

    public function test_the_super_admin_has_no_per_booking_type_permission(): void
    {
        $this->assertSame(
            0,
            DB::table('permissions')->where('name', 'like', 'super_admin%')->count()
        );
    }

    public function test_every_booking_type_is_linked_to_its_roles(): void
    {
        $roleIdByPrefix = [];

        foreach (RoleEnum::cases() as $role) {
            $roleIdByPrefix[$role->toPermissionEnum()->value] = $role->value;
        }

        foreach ($this->expectedPrefixes() as $bookingTypeId => $prefixes) {
            $expected = array_map(fn (string $prefix): int => $roleIdByPrefix[$prefix], $prefixes);
            sort($expected);

            $roleIds = DB::table('booking_type_has_roles')
                ->where('booking_type_id', $bookingTypeId)
                ->orderBy('role_id')
                ->pluck('role_id')
                ->map(fn($id) => (int) $id)
                ->all();

            $this->assertSame($expected, $roleIds, 'booking type ' . $bookingTypeId);
        }
    }

    public function test_seeding_the_roles_of_the_types_again_drops_the_ones_a_type_no_longer_has(): void
    {
        // A link no type has any more: a control officer of the barber type. A database seeded before the clearance grant got its
        // own route still links the plain user to it.
        DB::table('booking_type_has_roles')->insert([
            ['booking_type_id' => 5, 'role_id' => RoleEnum::TRANSPORTATION_CONTROL_OFFICER->value, 'created_at' => now(), 'updated_at' => now()],
            ['booking_type_id' => 14, 'role_id' => RoleEnum::USER->value, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->assertSame(7, DB::table('booking_type_has_roles')->where('booking_type_id', 5)->count());

        $this->seed(BookingTypeHasRoleSeeder::class);

        $this->assertSame(
            [RoleEnum::ADMIN->value, RoleEnum::APPROVER->value, RoleEnum::VICE_APPROVER->value, RoleEnum::USER->value, RoleEnum::BARBER->value, RoleEnum::CONTROL_OFFICER->value],
            DB::table('booking_type_has_roles')->where('booking_type_id', 5)->orderBy('role_id')->pluck('role_id')->map(fn ($id): int => (int) $id)->all()
        );
        $this->assertSame(
            [RoleEnum::INFOSEC_OFFICER->value, RoleEnum::ADMIN_INFOSEC->value, RoleEnum::DEPARTMENT_SECURITY_OFFICER->value, RoleEnum::INTERVIEW_COORDINATOR->value],
            DB::table('booking_type_has_roles')->where('booking_type_id', 14)->orderBy('role_id')->pluck('role_id')->map(fn ($id): int => (int) $id)->all()
        );
        $this->assertSame(5, DB::table('booking_type_has_roles')->where('booking_type_id', 8)->count(), 'the other types keep their roles');
        $this->assertSame(5, DB::table('booking_type_has_roles')->where('booking_type_id', 10)->count(), 'out-unit food has the control officer since the flow switch');
        $this->assertSame(5, DB::table('booking_type_has_roles')->where('booking_type_id', 11)->count(), 'in-unit food has the officer who only follows');
        $this->assertSame(79, DB::table('booking_type_has_roles')->count());
    }

    public function test_each_booking_type_can_reach_its_own_statuses(): void
    {
        // 20 shared with the mobile app (waiting_for_cancellation_approval included), 5 of the clearance grant route
        // (101-105, the ביטחון מידע status block) and 2 of the ICT service desk route (151 and the gate's 152).
        $this->assertSame(27, DB::table('statuses')->count());
        $this->assertSame([101, 102, 103, 104, 105, 151, 152], DB::table('statuses')->where('id', '>=', 100)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame(21, DB::table('action_types')->count());

        // Status 19 reaches types 3, 4, 8, 10, 11, 13, status 20 the two food types; the control officer's 17/18 reach 8 and 10 (the 2026-11-25
        // flow switch moved them from in-unit 11); an ICT type reaches the service desk route's five statuses
        // (1, 151, 5, 7, 6), and a gated one two more - the gate (152) and its refusal (4).
        $expectedCounts = [1 => 8, 2 => 8, 3 => 9, 4 => 9, 5 => 6, 8 => 14, 10 => 12, 11 => 10, 13 => 9, 14 => 6, 15 => 8, 20 => 5, 24 => 7, 25 => 5, 26 => 7];

        foreach ($expectedCounts as $bookingTypeId => $count) {
            $this->assertSame(
                $count,
                DB::table('booking_type_has_statuses')->where('booking_type_id', $bookingTypeId)->count(),
                'booking type ' . $bookingTypeId
            );
        }
    }

    /** @return array<int, int> */
    private function statusIdsOf(int $bookingTypeId): array
    {
        return DB::table('booking_type_has_statuses')->where('booking_type_id', $bookingTypeId)->orderBy('status_id')->pluck('status_id')->map(fn ($id): int => (int) $id)->all();
    }

    /** The barber's answer (11, 12), the cancellation by the people above (7), by the requester (6) and by a change of the schedule (13): no statuses of the approver chain. */
    public function test_the_barber_booking_has_only_its_own_statuses(): void
    {
        // This is what the barber's dashboard lists, so the vice approver's and the approver's answers are not on it.
        $this->assertSame([1, 6, 7, 11, 12, 13], $this->statusIdsOf(5));
        $this->assertSame([1, 3, 4, 5, 6, 7, 15, 16], $this->statusIdsOf(1), 'the standard route is untouched');
    }

    /** The clearance grant has a route of its own: its five steps and the refusal, nothing of the approver chain. */
    public function test_the_clearance_grant_has_only_the_statuses_of_its_route(): void
    {
        $this->assertSame([4, 101, 102, 103, 104, 105], $this->statusIdsOf(14));
        $this->assertSame([1, 3, 4, 5, 6, 7, 15, 16], $this->statusIdsOf(15), 'the other infosec types keep the standard route');
    }

    public function test_seeding_the_statuses_of_the_types_again_drops_the_ones_a_type_no_longer_has(): void
    {
        // A database seeded before the barber route changed still links the old statuses to the barber; one seeded before the clearance
        // grant got its route still links the generic statuses to it.
        DB::table('booking_type_has_statuses')->insert([
            ['booking_type_id' => 5, 'status_id' => 3, 'created_at' => now(), 'updated_at' => now()],
            ['booking_type_id' => 5, 'status_id' => 15, 'created_at' => now(), 'updated_at' => now()],
            ['booking_type_id' => 14, 'status_id' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->assertSame([1, 3, 6, 7, 11, 12, 13, 15], $this->statusIdsOf(5));

        $this->seed(BookingTypeHasStatusSeeder::class);

        $this->assertSame([1, 6, 7, 11, 12, 13], $this->statusIdsOf(5));
        $this->assertSame([4, 101, 102, 103, 104, 105], $this->statusIdsOf(14));
        $this->assertSame(8, count($this->statusIdsOf(1)));
        $this->assertSame(14, count($this->statusIdsOf(8)));
        $this->assertSame([1, 3, 4, 5, 6, 7, 15, 16, 17, 18, 19, 20], $this->statusIdsOf(10), 'out-unit food: the control officer stage, the external wait and the request to cancel');
        $this->assertSame([1, 3, 4, 5, 6, 7, 15, 16, 19, 20], $this->statusIdsOf(11), 'in-unit food: the standard route, the external wait and the request to cancel');
    }

    /** The management layer's columns are part of the create-table migrations (the development database is rebuilt with run:all), and its tables exist. */
    public function test_the_management_columns_and_tables_exist(): void
    {
        $columns = [
            'bookings' => ['version', 'ext_status_id', 'parked_status_id', 'status_source', 'status_changed_at', 'handler_user_id', 'handler_assigned_at', 'stage_due_at'],
            'application_logs' => ['status_id', 'source', 'correlation_id'],
            'units' => ['internal_name', 'name_en', 'application_id', 'application_name', 'is_exported'],
            'departments' => ['name_en', 'application_id', 'application_name', 'is_exported', 'is_deleted'],
            'users' => ['department_id', 'is_exported_role'],
            'form_fields' => ['version', 'position', 'is_active', 'section', 'col_span', 'lookup_source', 'autofill_key'],
            'option_fields' => ['is_active', 'code'],
            'group_booking_types' => ['topic'],
            'booking_types' => ['description', 'application_id'],
        ];

        foreach ($columns as $table => $names) {
            $this->assertTrue(Schema::hasColumns($table, $names), "{$table} lacks one of: " . implode(', ', $names));
        }

        // 2026-12-10: code_num / code_name were renamed application_id / application_name. A fresh install gets the
        // new names only - the 2026-12-01 migration must not add the old ones beside them.
        foreach (['units' => ['code_num', 'code_name'], 'departments' => ['code_num', 'code_name']] as $table => $names) {
            foreach ($names as $name) {
                $this->assertFalse(Schema::hasColumn($table, $name), "{$table}.{$name} was renamed and must be gone");
            }
        }

        foreach (['departments', 'sla_targets', 'audit_log', 'audit_log_head', 'idempotency_keys', 'sync_files', 'sync_conflicts'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "table {$table} is missing");
        }
    }

    /**
     * The id contract of the three systems (SystemDomainEnum): מפקדת מחנה shares its ids one-to-one with the mobile
     * app (the b2r files carry raw field/option ids and the import resolves them BY ID); ביטחון מידע and תקשוב each
     * own a block per table, so adding rows to one system never renumbers another; rows created on the web (custom
     * fields, option editors) live from 5001 / 50001.
     */
    public function test_form_field_and_option_ids_respect_the_system_domain_contract(): void
    {
        // The mobile-owned "בחירת רמ"ד תו"ב" fields sit at the exact mobile ids, their options at 351-362 (six per field
        // since the 2026-11-25 flow switch: field 106 moved to out-unit food and 'ליד' joined the groups).
        $this->assertSame(
            [106 => 'vice_approver_handler_out_unit_food_booking', 107 => 'vice_approver_handler_transportation_booking'],
            DB::table('form_fields')->whereIn('id', [106, 107])->orderBy('id')->pluck('field_name', 'id')->all()
        );
        $this->assertSame(range(109, 115), DB::table('form_fields')->where('field_name', 'like', 'vice_approver_handler_%')->whereNotIn('id', [106, 107])->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all(), 'and since 2026-12-31 every camp type has one');
        $this->assertSame(
            range(351, 362),
            DB::table('option_fields')->whereIn('form_field_id', [106, 107])->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all()
        );

        $this->assertSame('supply_address_in_unit_food_booking', DB::table('form_fields')->where('id', 108)->value('field_name'));

        // Every system's fields and options stay inside its own block (customs from 5001/50001 allowed anywhere).
        $blocks = [
            'camp' => [self::LEGACY_TYPE_IDS, [1, 1000], [1, 10000]],
            'infosec' => [[14, 15, 16], [1001, 2999], [10001, 29999]],
            'ict' => [self::ICT_TYPE_IDS, [3001, 4999], [30001, 49999]],
        ];

        foreach ($blocks as $system => [$typeIds, [$fieldFloor, $fieldCeiling], [$optionFloor, $optionCeiling]]) {
            $this->assertSame(0, DB::table('form_fields')
                ->whereIn('booking_type_id', $typeIds)
                ->where(fn ($q) => $q->where('id', '<', $fieldFloor)->orWhere('id', '>', $fieldCeiling))
                ->where('id', '<', 5001)
                ->count(), "a {$system} field left its block {$fieldFloor}-{$fieldCeiling}");

            $this->assertSame(0, DB::table('option_fields')
                ->join('form_fields', 'form_fields.id', '=', 'option_fields.form_field_id')
                ->whereIn('form_fields.booking_type_id', $typeIds)
                ->where(fn ($q) => $q->where('option_fields.id', '<', $optionFloor)->orWhere('option_fields.id', '>', $optionCeiling))
                ->where('option_fields.id', '<', 50001)
                ->count(), "a {$system} option left its block {$optionFloor}-{$optionCeiling}");
        }

        // A status or role of a web system's block is linked only to that system's booking types - with one deliberate
        // crossing: the ביטחון מידע officer stands at the gate of the תקשוב types that need an approval (SystemDomainContractSeeder).
        $this->assertSame(0, DB::table('booking_type_has_statuses')->whereBetween('status_id', [101, 149])->whereNotIn('booking_type_id', [14, 15, 16])->count());
        $this->assertSame(0, DB::table('booking_type_has_statuses')->whereBetween('status_id', [151, 199])->whereNotIn('booking_type_id', self::ICT_TYPE_IDS)->count());
        $this->assertSame(0, DB::table('booking_type_has_roles')->whereBetween('role_id', [101, 149])->whereNotIn('booking_type_id', [14, 15, 16, ...self::GATED_ICT_TYPE_IDS])->count());
        $this->assertSame(0, DB::table('booking_type_has_roles')->whereBetween('role_id', [151, 199])->whereNotIn('booking_type_id', self::ICT_TYPE_IDS)->count());

        // The camp band itself is contiguous with the mobile seed (fields 1-115, options 1-368 today).
        $this->assertSame(115, DB::table('form_fields')->where('id', '<=', 1000)->count());
        $this->assertSame(368, DB::table('option_fields')->where('id', '<=', 10000)->count());
    }

    public function test_the_production_seeders_can_run_again_without_duplicating_anything(): void
    {
        $tables = [
            'units', 'group_booking_types', 'booking_types', 'statuses', 'action_types', 'field_types',
            'form_fields', 'option_fields', 'system_references', 'system_reference_has_form_fields',
            'booking_type_has_statements', 'unit_has_booking_types', 'booking_type_has_statuses',
            'booking_type_has_roles', 'permissions', 'roles',
        ];

        $before = array_map(fn(string $table) => DB::table($table)->count(), $tables);

        $this->seed(ProdSeeder::class);

        $this->assertSame($before, array_map(fn(string $table) => DB::table($table)->count(), $tables));
    }
}
