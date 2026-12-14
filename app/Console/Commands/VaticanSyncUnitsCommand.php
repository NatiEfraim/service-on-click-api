<?php

namespace App\Console\Commands;

use App\Models\Unit;
use App\Services\VaticanSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Nightly at 00:00 (routes/console.php): Vatican's unit list into units (rows with in_system false are Vatican-only).
 *
 * By hand: `php artisan vatican:sync-units --dry-run` asks the real Vatican and runs the whole sync, then undoes every
 * change and prints what would have happened - a safe check of the connection and of what Vatican returns.
 */
class VaticanSyncUnitsCommand extends Command
{
    protected $signature = 'vatican:sync-units {--dry-run : Ask Vatican and show what would change, without saving anything}';

    protected $description = 'Copy every unit Vatican knows into units (the list a new unit is picked from).';

    public function handle(VaticanSyncService $sync): int
    {
        return $this->run_(fn (): array => $sync->syncUnits(), fn () => $this->showUnits());
    }

    /**
     * Runs the sync; with --dry-run inside a transaction that is rolled back after $show has printed the result.
     * @param callable(): array{ok: bool, message: string, counts: array<string, int>} $sync
     */
    protected function run_(callable $sync, callable $show): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->warn('DRY RUN: Vatican is asked for real, but nothing is saved.');
            DB::beginTransaction();
        }

        try {
            $result = $sync();

            if ($result['ok']) {
                $show();
            }
        } finally {
            if ($dryRun) {
                DB::rollBack();
            }
        }

        return $this->report($result, $dryRun);
    }

    /** @param array{ok: bool, message: string, counts: array<string, int>} $result */
    protected function report(array $result, bool $dryRun = false): int
    {
        if (!$result['ok']) {
            $this->error($result['message']);

            return self::FAILURE;
        }

        $this->info($result['message'] . ($dryRun ? ' (dry run: nothing was saved)' : ''));
        $this->table(['', 'count'], collect($result['counts'])->map(fn (int $count, string $name): array => [$name, $count])->values()->all());

        return self::SUCCESS;
    }

    /** What the list looks like after the sync: a sample, and which units of ours are linked. */
    private function showUnits(): void
    {
        $active = Unit::withVatican()->whereNotNull('vatican_id')->where('is_active', true)->orderBy('vatican_name');

        $this->line('Active Vatican units: ' . $active->count() . ' (first 15):');
        $this->table(['vatican_id', 'name'], $active->limit(15)->get(['vatican_id', 'vatican_name'])->toArray());

        $linked = Unit::query()->whereNotNull('vatican_id')->where('is_deleted', false)->get()
            ->map(fn (Unit $unit): array => [$unit->id, $unit->name, $unit->displayName(), $unit->vatican_id])->all();

        $this->line('Our units linked to Vatican:');
        $linked === [] ? $this->warn('  none') : $this->table(['id', 'letter', 'name', 'vatican_id'], $linked);
    }
}
