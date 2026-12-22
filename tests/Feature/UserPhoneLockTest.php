<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Rank;
use App\Models\User;

/**
 * 2026-12-22: a phone already there (Vatican's nightly sync writes it) is not changed from the web console, by the
 * commander or by the super admin; only an empty phone is filled. The rank keeps its own Vatican lock.
 */
class UserPhoneLockTest extends ManagementTestCase
{
    private const ADMIN_BASE = '/api/bookings-admin-management';

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function details(string $actor, User $user, array $body)
    {
        return $this->as($actor)->putJson(self::ADMIN_BASE . "/users/{$user->uuid}/details", $body);
    }

    public function test_an_empty_phone_is_filled_and_then_stays_as_it_is(): void
    {
        $person = User::where('personal_number', self::PLAIN_USER)->firstOrFail();
        $person->forceFill(['phone' => null])->save();

        $this->details(self::ADMIN, $person, ['phone' => '054-3524993'])->assertOk()->assertJsonPath('data.phone', '0543524993');

        foreach ([self::ADMIN, self::SUPER_ADMIN] as $actor) {
            $this->details($actor, $person, ['phone' => '0507654321'])->assertUnprocessable()
                ->assertJsonPath('message', 'הטלפון כבר קיים (מ־Vatican) ואינו ניתן לעריכה; ניתן להזין טלפון רק כשהשדה ריק');
            $this->details($actor, $person, ['phone' => null])->assertUnprocessable();
        }

        $this->assertSame('0543524993', $person->fresh()->phone);
        $this->assertSame(4, AuditLog::where(['action' => 'user.details.change', 'result' => 'denied', 'reason' => 'phone_already_set'])->count());
    }

    public function test_the_same_phone_sent_back_in_any_spelling_is_no_change(): void
    {
        $person = User::where('personal_number', self::PLAIN_USER)->firstOrFail();
        // Vatican writes the number as it has it, hyphen included.
        $person->forceFill(['phone' => '054-3524993'])->save();

        $this->details(self::ADMIN, $person, ['phone' => '0543524993'])->assertOk();
        $this->details(self::SUPER_ADMIN, $person, ['phone' => '054-3524993'])->assertOk();

        $this->assertDatabaseMissing('audit_log', ['reason' => 'phone_already_set']);
    }

    public function test_a_rank_from_vatican_stays_locked_and_an_empty_rank_is_filled(): void
    {
        $rankIds = [
            (int) Rank::query()->create(['vatican_id' => 'test-rank-1', 'name' => 'סמל', 'is_active' => true])->id,
            (int) Rank::query()->create(['vatican_id' => 'test-rank-2', 'name' => 'רב"ט', 'is_active' => true])->id,
        ];

        $person = User::where('personal_number', self::PLAIN_USER)->firstOrFail();
        $person->forceFill(['rank_id' => $rankIds[0], 'is_rank_from_vatican' => true])->save();

        $this->details(self::ADMIN, $person, ['rank_id' => $rankIds[1]])->assertUnprocessable();
        $this->details(self::SUPER_ADMIN, $person, ['rank_id' => $rankIds[1]])->assertUnprocessable();

        $person->forceFill(['rank_id' => null, 'is_rank_from_vatican' => false])->save();
        $this->details(self::ADMIN, $person, ['rank_id' => $rankIds[1]])->assertOk()->assertJsonPath('data.rank_id', $rankIds[1]);
    }
}
