<?php

namespace App\Console\Commands;

use App\Services\VaticanSyncService;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Nightly at 00:15 (routes/console.php), after the units and the ranks: the people of חט"ל from Vatican, each with their
 * rank (users.rank_id); a סגן or a סרן gets role USER with user_1, so they can book a car in both applications.
 *
 * By hand: `php artisan vatican:sync-users --dry-run` pulls the real people and runs the whole sync - who would be
 * created, updated, restored and deleted - then undoes every change. Run vatican:sync-units first (for real) if the
 * Vatican list is still empty, or חט"ל is not linked yet, and vatican:sync-ranks if the ranks table is still empty.
 *
 * `--report="C:\path\file.xlsx"` also writes every person the sync touched to an Excel file, with each one's
 * details before and after. With --dry-run it shows what WOULD happen.
 */
class VaticanSyncUsersCommand extends VaticanSyncUnitsCommand
{
    protected $signature = 'vatican:sync-users
        {--dry-run : Ask Vatican and show what would change, without saving anything}
        {--report= : Write the people it creates, updates and deletes, before and after, to this .xlsx file}';

    protected $description = 'Bring the people of חט"ל from Vatican: update, create, and mark deleted the plain users who left.';

    private const FIELDS = [
        'personal_number' => 'מספר אישי',
        'personal_id' => 'ת"ז',
        'full_name' => 'שם מלא',
        'phone' => 'טלפון',
        'rank' => 'דרגה',
        'unit_id' => 'יחידה (id)',
        'is_deleted' => 'מחוק',
        'roles' => 'תפקידים',
        'car_booking' => 'הזמנת רכב',
        'bookings' => 'קריאות',
    ];

    private const SHEETS = [
        'created' => 'נוצרים',
        'updated' => 'מתעדכנים',
        'restored' => 'משוחזרים',
        'deleted' => 'נמחקים סופית (עם הקריאות)',
        'kept_with_role' => 'נשמרים (בעלי תפקיד)',
        'in_other_unit' => 'ביחידה אחרת',
        'unchanged' => 'ללא שינוי',
        'skipped' => 'דולגו',
    ];

    public function handle(VaticanSyncService $sync): int
    {
        $code = $this->run_(fn (): array => $sync->syncUsers(), fn () => null);

        $path = $this->option('report');
        if (is_string($path) && $path !== '') {
            $this->writeReport($path, $sync->changes(), (bool) $this->option('dry-run'));
            $this->info("Report written: {$path}");
        }

        return $code;
    }

    /** @param array<int, array{action: string, id: ?int, before: ?array<string, mixed>, after: ?array<string, mixed>}> $changes */
    private function writeReport(string $path, array $changes, bool $dryRun): void
    {
        $writer = new Writer(new Options());
        $writer->openToFile($path);

        $byAction = [];
        foreach ($changes as $change) {
            $byAction[$change['action']][] = $change;
        }

        // Summary first.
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
            $sheet->setName($title);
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
