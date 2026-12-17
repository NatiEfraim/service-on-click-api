<?php

namespace Tests\Feature;

use App\Models\Rank;
use App\Services\VaticanSyncService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * vatican:sync-ranks (nightly 00:05): Vatican's GET /api/ranks into `ranks` - vatican_id, name, sap_id, is_exported
 * (false = waiting for an export to the application), is_active, synced_at.
 */
class VaticanSyncRanksTest extends TestCase
{
    use RefreshDatabase;

    /** What the fake Vatican answers GET /api/ranks with: rows (or a body), an HTTP status, or 'down'. */
    private array|int|string $answer = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.vatican.url' => 'http://vatican.test', 'services.vatican.token' => 'vatican-secret']);
        Log::spy();

        // ONE url-aware fake (Http::fake() stacks, first match wins): each test changes $answer instead.
        Http::fake(function (Request $request) {
            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/api/systems/login' => Http::response(['access_token' => 'vatican-token']),
                '/api/ranks' => match (true) {
                    $this->answer === 'down' => throw new ConnectionException('Vatican is down'),
                    is_int($this->answer) => Http::response(['message' => 'no'], $this->answer),
                    default => Http::response($this->answer),
                },
                default => Http::response(['message' => 'not found'], 404),
            };
        });
    }

    /** A rank as the dev Vatican spells it (2026-12-15: id, name, sap_id, deleted_at). */
    private function rank(int $id, ?string $name, ?string $sapId, ?string $deletedAt = null): array
    {
        return ['id' => $id, 'name' => $name, 'sap_id' => $sapId, 'deleted_at' => $deletedAt];
    }

    /** @return array<string, array{name: ?string, sap_id: ?string, is_active: bool, is_exported: bool}> by vatican_id */
    private function table(): array
    {
        return Rank::query()->orderBy('id')->get()->mapWithKeys(fn (Rank $rank): array => [$rank->vatican_id => [
            'name' => $rank->name,
            'sap_id' => $rank->sap_id,
            'is_active' => $rank->is_active,
            'is_exported' => $rank->is_exported,
        ]])->all();
    }

    /** What a future export would do once it has sent every rank: markExported() with the versions it read. */
    private function exportAll(): void
    {
        Rank::markExported(Rank::query()->toBase()->pluck('updated_at', 'id')->all());
        $this->assertSame(0, Rank::query()->where('is_exported', false)->count());
    }

    /** @return array<string, int> */
    private function sync(): array
    {
        $result = app(VaticanSyncService::class)->syncRanks();
        $this->assertTrue($result['ok'], $result['message']);

        return $result['counts'];
    }

    public function test_the_ranks_are_copied_with_their_sap_ids_and_wait_for_the_export(): void
    {
        $this->answer = [
            $this->rank(1, 'טוראי', '91'),
            $this->rank(9, 'רס"מ', null),
            $this->rank(21, 'אע"צ', null),
            $this->rank(30, 'דרגה שנמחקה', '99', '2026-01-01T00:00:00.000000Z'), // deleted in Vatican: left out
        ];

        $this->artisan('vatican:sync-ranks')
            ->expectsOutputToContain('Vatican ranks synced.')
            ->expectsOutputToContain('Ranks: 3 (3 active)')
            ->assertSuccessful();

        $this->assertSame([
            '1' => ['name' => 'טוראי', 'sap_id' => '91', 'is_active' => true, 'is_exported' => false],
            '9' => ['name' => 'רס"מ', 'sap_id' => null, 'is_active' => true, 'is_exported' => false],
            '21' => ['name' => 'אע"צ', 'sap_id' => null, 'is_active' => true, 'is_exported' => false],
        ], $this->table());
        $this->assertSame(3, Rank::query()->whereNotNull('synced_at')->count());

        // Run again, nothing changed in Vatican: nothing changes here either.
        $this->assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 3, 'deactivated' => 0], $this->sync());
    }

    public function test_a_changed_rank_waits_for_the_export_again_and_a_dropped_one_is_only_deactivated(): void
    {
        $this->answer = [$this->rank(1, 'טוראי', '91'), $this->rank(2, 'רב"ט', '85'), $this->rank(3, 'סמל', '82')];
        $this->assertSame(['created' => 3, 'updated' => 0, 'unchanged' => 0, 'deactivated' => 0], $this->sync());
        $this->exportAll();

        // Vatican renames 1, keeps 2 as it was, and no longer lists 3.
        $this->answer = [$this->rank(1, 'טוראי ראשון', '91'), $this->rank(2, 'רב"ט', '85')];
        $this->assertSame(['created' => 0, 'updated' => 1, 'unchanged' => 1, 'deactivated' => 1], $this->sync());

        $this->assertSame([
            '1' => ['name' => 'טוראי ראשון', 'sap_id' => '91', 'is_active' => true, 'is_exported' => false],
            '2' => ['name' => 'רב"ט', 'sap_id' => '85', 'is_active' => true, 'is_exported' => true],
            '3' => ['name' => 'סמל', 'sap_id' => '82', 'is_active' => false, 'is_exported' => false],
        ], $this->table());

        // 3 comes back, 2's sap_id changes, 1 stays: 3 is active again; 2 and 3 wait for the export, 1 does not.
        $this->exportAll();
        $this->answer = [$this->rank(1, 'טוראי ראשון', '91'), $this->rank(2, 'רב"ט', '86'), $this->rank(3, 'סמל', '82')];
        $this->assertSame(['created' => 0, 'updated' => 2, 'unchanged' => 1, 'deactivated' => 0], $this->sync());

        $this->assertSame([
            '1' => ['name' => 'טוראי ראשון', 'sap_id' => '91', 'is_active' => true, 'is_exported' => true],
            '2' => ['name' => 'רב"ט', 'sap_id' => '86', 'is_active' => true, 'is_exported' => false],
            '3' => ['name' => 'סמל', 'sap_id' => '82', 'is_active' => true, 'is_exported' => false],
        ], $this->table());

        // A rank Vatican deletes (deleted_at) is a dropped rank too; no row is ever deleted here.
        $this->answer = [$this->rank(1, 'טוראי ראשון', '91'), $this->rank(2, 'רב"ט', '86'), $this->rank(3, 'סמל', '82', '2026-12-15T00:00:00.000000Z')];
        $this->assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 2, 'deactivated' => 1], $this->sync());
        $this->assertFalse(Rank::query()->where('vatican_id', '3')->value('is_active'));
        $this->assertSame(3, Rank::query()->count());
    }

    public function test_a_rank_answers_to_its_own_id_in_the_application_until_it_is_given_another(): void
    {
        $this->answer = [$this->rank(1, 'טוראי', '91'), $this->rank(13, 'סגן', '27')];
        $this->sync();

        foreach (Rank::query()->get() as $rank) {
            $this->assertSame([(int) $rank->id, (int) $rank->id], [(int) $rank->application_id, $rank->applicationId()]);
        }

        // Another number is something new for the application: the rank waits again, and the next sync keeps the number.
        $this->exportAll();
        $segen = Rank::query()->where('vatican_id', '13')->firstOrFail();
        $segen->update(['application_id' => 500]);
        $this->assertFalse($segen->fresh()->is_exported);

        $this->assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 2, 'deactivated' => 0], $this->sync());
        $this->assertSame(500, (int) $segen->fresh()->application_id);
    }

    public function test_the_ids_and_names_are_read_in_either_spelling_and_a_rank_needs_only_its_id(): void
    {
        $this->answer = ['data' => [
            ['value' => '7', 'label' => 'רס"ל', 'sapId' => '76'],
            ['id' => 8, 'name' => '  ', 'sap_id' => '73'], // no name: kept, name null
            ['id' => 8, 'name' => 'כפול', 'sap_id' => '1'], // the same id again: the first counts
            ['name' => 'בלי מזהה', 'sap_id' => '5'],        // no id: left out
        ]];

        $this->assertSame(['created' => 2, 'updated' => 0, 'unchanged' => 0, 'deactivated' => 0], $this->sync());
        $this->assertSame([
            '7' => ['name' => 'רס"ל', 'sap_id' => '76', 'is_active' => true, 'is_exported' => false],
            '8' => ['name' => null, 'sap_id' => '73', 'is_active' => true, 'is_exported' => false],
        ], $this->table());
    }

    public function test_a_failed_or_empty_rank_list_changes_nothing(): void
    {
        $this->answer = [$this->rank(1, 'טוראי', '91'), $this->rank(2, 'רב"ט', '85')];
        $this->sync();
        $this->exportAll();
        $before = $this->table();

        // Vatican down, refusing, without the list, empty, or every rank deleted: no rank is touched.
        foreach (['down', 500, 403, 404, [], ['data' => []], [$this->rank(1, 'טוראי', '91', '2026-12-15T00:00:00.000000Z')]] as $answer) {
            $this->answer = $answer;
            $this->artisan('vatican:sync-ranks')->assertFailed();
            $this->assertSame($before, $this->table(), 'answer ' . json_encode($answer));
        }

        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'Vatican returned no ranks; nothing was changed.'));
        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'Vatican did not return the ranks'));
    }

    public function test_a_dry_run_asks_vatican_shows_the_ranks_and_saves_nothing(): void
    {
        $this->answer = [$this->rank(1, 'טוראי', '91'), $this->rank(21, 'אע"צ', null)];

        $this->artisan('vatican:sync-ranks --dry-run')
            ->expectsOutputToContain('DRY RUN')
            ->expectsOutputToContain('Ranks: 2 (2 active)')
            ->expectsOutputToContain('אע"צ')
            ->expectsOutputToContain('nothing was saved')
            ->assertSuccessful();

        $this->assertSame(0, Rank::query()->count());
    }

    public function test_it_runs_every_night_at_00_05_between_the_units_and_the_users(): void
    {
        $cron = collect(app(Schedule::class)->events())
            ->mapWithKeys(fn ($event): array => [trim(str_replace(["'", '"'], '', explode('artisan', (string) $event->command)[1] ?? '')) => $event->expression]);

        $this->assertSame('0 0 * * *', $cron['vatican:sync-units'] ?? null);
        $this->assertSame('5 0 * * *', $cron['vatican:sync-ranks'] ?? null);
        $this->assertSame('15 0 * * *', $cron['vatican:sync-users'] ?? null);
    }
}
