<?php

namespace Tests\Feature;

use App\Models\User;

/**
 * The users search of the management screen ("כל המשתמשים", GET /api/users/{search}): any part of the full name, the
 * personal number or the ID number counts, not only the start - the same rule as the web console's "בעלי תפקידים" tab.
 */
class UserSearchTest extends ManagementTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        User::factory()->create(['full_name' => 'יניב ביטון', 'personal_number' => '5550101', 'unit_id' => 1]);
        User::factory()->create(['full_name' => 'נתן חיים מססה', 'personal_number' => '99810738', 'personal_id' => '312345678', 'unit_id' => 1]);
        User::factory()->create(['full_name' => 'דנה כהן', 'personal_number' => '5550202', 'unit_id' => 1]);
    }

    /** @return array<int, string> the names the super admin finds for $search */
    private function found(string $search): array
    {
        return collect(
            $this->actingAsPersonalNumber(self::SUPER_ADMIN)->getJson('/api/users/' . rawurlencode($search))->assertOk()->json('data')
        )->pluck('name')->all();
    }

    public function test_a_word_anywhere_in_the_name_finds_the_person(): void
    {
        $this->assertContains('יניב ביטון', $this->found('ביטון'));
        $this->assertNotContains('דנה כהן', $this->found('ביטון'));
        $this->assertContains('נתן חיים מססה', $this->found('חיים'));
        $this->assertContains('נתן חיים מססה', $this->found('יים'));
    }

    public function test_several_words_match_in_any_order(): void
    {
        $this->assertContains('נתן חיים מססה', $this->found('חיים מססה'));
        $this->assertContains('נתן חיים מססה', $this->found('מססה נתן'));
        $this->assertNotContains('נתן חיים מססה', $this->found('מססה ביטון'));
    }

    public function test_the_search_without_its_spaces_still_finds_the_name_as_older_consoles_send_it(): void
    {
        $this->assertContains('נתן חיים מססה', $this->found('חייםמססה'));
    }

    public function test_any_digits_inside_the_personal_number_or_the_id_number_find_the_person(): void
    {
        $this->assertSame(['נתן חיים מססה'], $this->found('9981073'));
        $this->assertContains('נתן חיים מססה', $this->found('98'));
        $this->assertContains('נתן חיים מססה', $this->found('0738'));
        $this->assertContains('נתן חיים מססה', $this->found('2345'));
        $this->assertNotContains('יניב ביטון', $this->found('0738'));
    }

    public function test_a_name_word_and_a_number_together(): void
    {
        $this->assertSame(['נתן חיים מססה'], $this->found('חיים 0738'));
    }

    public function test_like_wildcards_typed_in_are_taken_literally(): void
    {
        $this->assertSame([], $this->found('ב_טון'));
    }

    public function test_more_than_nine_digits_is_refused(): void
    {
        $this->actingAsPersonalNumber(self::SUPER_ADMIN)->getJson('/api/users/1234567890')->assertStatus(422);
    }
}
