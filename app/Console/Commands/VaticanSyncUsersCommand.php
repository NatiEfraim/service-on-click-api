<?php

namespace App\Console\Commands;

use App\Jobs\RunVaticanSyncJob;
use App\Models\VaticanSyncRun;
use App\Services\VaticanSyncService;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

class VaticanSyncUsersCommand extends VaticanSyncUnitsCommand
{
    protected $signature = 'vatican:sync-users
        {--sync : Run here, 300 people at a time, instead of queueing the run}
        {--dry-run : Ask Vatican and show what would change, without saving anything (runs here)}
        {--report= : Write the people it creates, updates and marks inactive, before and after, to this .xlsx file (runs here)}';

    protected $description = 'Bring the people of חט"ל from Vatican, 300 at a time on the queue: update and create them. Then everybody here: who moved to another unit the application has is a plain user there, everybody else who left is marked inactive (roles taken, open bookings canceled).';

    private const FIELDS = [
        'personal_number' => 'מספר אישי',
        'personal_id' => 'ת"ז',
        'full_name' => 'שם מלא',
        'phone' => 'טלפון',
        'rank' => 'דרגה',
        'unit_id' => 'יחידה (id)',
        'department_id' => 'מחלקה (id)',
        'is_deleted' => 'לא פעיל',
        'roles' => 'תפקידים',
        'car_booking' => 'הזמנת רכב',
        'bookings' => 'קריאות',
        'open_bookings' => 'קריאות פתוחות',
    ];

    private const SHEETS = [
        'created' => 'נוצרים',
        'updated' => 'מתעדכנים',
        'restored' => 'חוזרים לפעילות',
        'moved' => 'עוברים ליחידה (כמשתמש רגיל)',
        'deleted' => 'לא פעילים (תפקידים הוסרו, קריאות בוטלו)',
        'unchanged' => 'ללא שינוי',
        'skipped' => 'דולגו',
    ];

    public function handle(VaticanSyncService $sync): int
    {
        $path = $this->option('report');
        $report = is_string($path) && $path !== '';

        if (!$this->option('sync') && !$this->option('dry-run') && !$report) {
            return $this->queue();
        }

        $code = $this->run_(fn (): array => $sync->syncUsers(), fn () => null);

        if ($report) {
            $this->writeReport($path, $sync->changes(), (bool) $this->option('dry-run'));
            $this->info("Report written: {$path}");
        }

        return $code;
    }

    private function queue(): int
    {
        $run = VaticanSyncRun::open('users');

        if ($run === null) {
            $this->error('A people sync is already running, so this one was not started.');

            return self::FAILURE;
        }

        RunVaticanSyncJob::dispatch($run->id);
        $run->refresh();

        if ($run->status === VaticanSyncRun::COMPLETED || $run->status === VaticanSyncRun::FAILED) {
            return $this->report(['ok' => $run->status === VaticanSyncRun::COMPLETED, 'message' => (string) $run->message, 'counts' => $run->counts ?? []]);
        }

        $this->info("Queued as run {$run->id}: the queue saves the people " . VaticanSyncService::USERS_SLICE_ROWS . ' at a time, then checks who moved and who left.');

        return self::SUCCESS;
    }

    private function writeReport(string $path, array $changes, bool $dryRun): void
    {
        $writer = new Writer(new Options());
        $writer->openToFile($path);

        $byAction = [];
        foreach ($changes as $change) {
            $byAction[$change['action']][] = $change;
        }

        $sheet = $writer->getCurrentSheet();
        $sheet->setName('סיכום');
        $sheet->setSheetView(new SheetView(rightToLeft: true));
        $writer->addRow(Row::fromValues([$dryRun ? 'הרצת ניסיון - שום דבר לא נשמר' : 'הרצה אמיתית', now()->format('Y-m-d H:i')]));
        $writer->addRow(Row::fromValues(['פעולה', 'כמות']));
        foreach (self::SHEETS as $action => $title) {
            $writer->addRow(Row::fromValues([$title, count($byAction[$action] ?? [])]));
        }

        foreach (self::SHEETS as $action => $title) {
            $writer->addNewSheetAndMakeItCurrent();
            $sheet = $writer->getCurrentSheet();
            $sheet->setName(mb_substr($title, 0, 31));
            $sheet->setSheetView(new SheetView(rightToLeft: true, freezeRow: 2));

            $header = ['id'];
            foreach (self::FIELDS as $label) {
                $header[] = "{$label} - לפני";
                $header[] = "{$label} - אחרי";
            }
            $header[] = 'מה השתנה';
            $writer->addRow(Row::fromValues($header));

            foreach ($byAction[$action] ?? [] as $change) {
                $row = [$change['id'] ?? ''];
                $diff = [];
                foreach (self::FIELDS as $field => $label) {
                    $before = $change['before'][$field] ?? null;
                    $after = $change['after'][$field] ?? null;
                    $row[] = $this->cell($before, $change['before'] === null);
                    $row[] = $this->cell($after, $change['after'] === null);
                    if ($change['before'] !== null && $before !== $after) {
                        $diff[] = $label;
                    }
                }
                $row[] = $change['before'] === null ? 'חדש' : implode(', ', $diff);
                $writer->addRow(Row::fromValues($row));
            }
        }

        $writer->close();
    }

    private function cell(mixed $value, bool $none): string
    {
        if ($none) {
            return '';
        }

        return is_bool($value) ? ($value ? 'כן' : 'לא') : (string) ($value ?? '');
    }
}
