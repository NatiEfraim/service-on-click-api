<?php

namespace App\Console\Commands;

use App\Models\Rank;
use App\Services\VaticanSyncService;

class VaticanSyncRanksCommand extends VaticanSyncUnitsCommand
{
    protected $signature = 'vatican:sync-ranks {--dry-run : Ask Vatican and show what would change, without saving anything}';

    protected $description = 'Copy every rank Vatican knows into ranks.';

    public function handle(VaticanSyncService $sync): int
    {
        return $this->run_(fn (): array => $sync->syncRanks(), fn () => $this->showRanks());
    }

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
