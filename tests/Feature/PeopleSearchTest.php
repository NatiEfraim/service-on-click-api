<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\User;
use Spatie\Permission\PermissionRegistrar;

/**
 * The one people search (App\Support\PeopleSearch, 2026-12-13) behind the role holders (get-approvers) and the commanders
 * (get-admins) - all the people (/users) are covered by UserSearchTest: any part of the full name or of the numbers
 * counts, not only the start, and the best matches come first.
 */
class PeopleSearchTest extends ManagementTestCase
{
    private const ADMIN_BASE = '/api/bookings-admin-management';

    private const SUPER = '/api/bookings-super-admin-management';

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    /** @return array<int, string> the personal numbers the super admin is answered with at that address, in the order sent */
    private function found(string $path): array
    {
        return array_map('strval', array_column($this->as(self::SUPER_ADMIN)->getJson($path)->assertOk()->json('data'), 'personal_number'));
    }

    public function test_the_role_holders_are_found_by_any_part_of_the_name_or_the_numbers(): void
    {
        $this->createPerson('99810738', RoleEnum::APPROVER, ['full_name' => 'נתן חיים מססה', 'personal_id' => '213103088']);
        $this->createPerson('6999168', RoleEnum::VICE_APPROVER, ['full_name' => 'יניב ביטון']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $search = fn (string $text): array => $this->found(self::ADMIN_BASE . '/get-approvers?identifier=' . rawurlencode($text));

        $this->assertContains('6999168', $search('ביטון'), 'a word inside the name');
        $this->assertContains('99810738', $search('מססה חיים'), 'the words in any order');
        $this->assertContains('99810738', $search('נתןחיים'), 'the name without its spaces');
        $this->assertContains('99810738', $search('0738'), 'digits inside the personal number');
        $this->assertContains('99810738', $search('103088'), 'digits inside the ID number');
        $this->assertNotContains('6999168', $search('810738'));
        $this->assertSame([], $search('חיים ביטון'), 'every word must match the same person');
    }

    public function test_the_commanders_are_found_by_any_part_of_the_name_or_the_numbers(): void
    {
        $this->createPerson('6999168', RoleEnum::ADMIN, ['full_name' => 'יניב ביטון']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $search = fn (string $text): array => $this->found(self::SUPER . '/get-admins?identifier=' . rawurlencode($text));

        $this->assertContains('6999168', $search('ביטון'));
        $this->assertContains('6999168', $search('ניב ביט'));
        $this->assertContains('6999168', $search('99916'));
        $this->assertSame([], $search('ב_טון'), 'LIKE wildcards are taken literally');
    }

    public function test_the_best_match_comes_first(): void
    {
        // Made first, so the plain id order would list it first: it only CONTAINS the numbers searched below.
        User::factory()->create(['full_name' => 'שם אחר', 'personal_number' => '199810738', 'unit_id' => 1]);
        User::factory()->create(['full_name' => 'נתן חיים מססה', 'personal_number' => '99810738', 'unit_id' => 1]);

        $search = fn (string $text): array => array_values(array_intersect(
            $this->found('/api/users/' . rawurlencode($text)),
            ['199810738', '99810738'],
        ));

        $this->assertSame(['99810738', '199810738'], $search('99810738'), 'the number that IS the search comes first');
        $this->assertSame(['99810738', '199810738'], $search('9981'), 'then the one that starts with it');
        $this->assertSame(['199810738', '99810738'], $search('810738'), 'when neither starts with it, the order of the rows');
    }
}
