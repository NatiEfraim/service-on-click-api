<?php

namespace App\Console\Commands;

use App\Models\Rank;
use App\Services\VaticanSyncService;

/**
 * Nightly at 00:05 (routes/console.php): Vatican's rank list into `ranks`.
 *
 * By hand: `php artisan vatican:sync-ranks --dry-run` asks the real Vatican and runs the whole sync, then undoes every
 * change and prints what would have happened - a safe check of the connection and of what Vatican returns.
 */
class VaticanSyncRanksCommand extends VaticanSyncUnitsCommand
{
    protected $signature = 'vatican:sync-ranks {--dry-run : Ask Vatican and show what would change, without saving anything}';

    protected $description = 'Copy every rank Vatican knows into ranks.';

    public function handle(VaticanSyncService $sync): int
    {
        return $this->run_(fn (): array => $sync->syncRanks(), fn () => $this->showRanks());
    }

    /** The ranks table after the sync (a short list: all of it). */
    private function showRanks(): void
    {
        $rows = Rank::query()->orderBy('id')->get()
            ->map(fn (Rank $rank): array => [
                $rank->id,
                $rank->vatican_id,
                $rank->name ?? '',
                $rank->sap_id ?? '',
                $rank->is_active ? 'yes' : 'no',
                $rank->is_exported ? 'yes' : 'no',
            ])->all();

        $this->line('Ranks: ' . count($rows) . ' (' . Rank::query()->where('is_active', true)->count() . ' active)');
        $this->table(['id', 'vatican_id', 'name', 'sap_id', 'active', 'exported'], $rows);
    }
}
