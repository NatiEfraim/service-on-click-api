<?php

namespace Tests\Unit;

use App\Support\ExcelWorkbook;
use App\Support\PhoneNumber;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\TestCase;

/** The names Excel accepts for a sheet, and a phone as people read it. No database. */
class ExcelWorkbookTest extends TestCase
{
    /** @return array<int, string> the names the sheets got */
    private function namesOf(array $asked): array
    {
        $path = tempnam(sys_get_temp_dir(), 'workbook_test_');
        $workbook = new ExcelWorkbook($path, new \DateTimeZone('Asia/Jerusalem'));

        foreach ($asked as $key => $name) {
            $workbook->addSheet($key, $name, ['a' => ['כותרת', 10]]);
        }

        $workbook->close();

        $reader = new Reader();
        $reader->open($path);
        $names = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            $names[] = $sheet->getName();
        }

        $reader->close();
        @unlink($path);

        return $names;
    }

    public function test_a_sheet_name_is_made_fit_for_excel(): void
    {
        $long = 'בקשה לפתיחת משתמש ברשת מסווגת של היחידה';

        $this->assertSame(
            ['קריאות', 'רכב הסעה', 'מזון "קר"', mb_substr($long, 0, 31), 'גיליון'],
            $this->namesOf(['קריאות', 'רכב/הסעה', 'מזון "קר"', $long, '???'])
        );
    }

    public function test_two_domains_with_one_name_get_two_sheets(): void
    {
        $long = str_repeat('א', 40);

        $this->assertSame(
            ['קריאות', 'קריאות 2', 'קריאות 3', str_repeat('א', 31), str_repeat('א', 29) . ' 2'],
            $this->namesOf(['קריאות', 'קריאות', 'קריאות', $long, $long])
        );
    }

    /** The sheet of one booking is read from top to bottom: parts with a title, every value beside its label, nothing to filter. */
    public function test_a_form_has_titled_parts_and_no_filter(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'workbook_test_');
        $workbook = new ExcelWorkbook($path, new \DateTimeZone('Asia/Jerusalem'));
        $workbook->addSheet('form', 'טופס', ['label' => ['מספר', 20], 'value' => ['17', 60, true]], isForm: true);
        $workbook->addSection('form', 'המבקש');
        $workbook->addRow('form', ['label' => 'שם', 'value' => 'דנה כהן']);
        $workbook->addRow('form', ['label' => 'כמות', 'value' => 40]);
        $workbook->addRow('form', ['label' => 'שעות', 'value' => 3.5]);
        $workbook->addRow('form', ['label' => 'ריק']);
        $workbook->addSheet('list', 'רשימה', ['a' => ['כותרת', 10]]);
        $workbook->addRow('list', ['a' => 'שורה']);
        $workbook->close();

        $reader = new Reader();
        $reader->open($path);
        $rows = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[$sheet->getName()][] = $row->toArray();
            }
        }

        $reader->close();
        $zip = new \ZipArchive();
        $zip->open($path);
        [$form, $list, $styles] = array_map(fn (string $part): string => (string) $zip->getFromName("xl/{$part}.xml"), ['worksheets/sheet1', 'worksheets/sheet2', 'styles']);
        $zip->close();
        @unlink($path);

        $this->assertEquals([['מספר', '17'], ['המבקש', ''], ['שם', 'דנה כהן'], ['כמות', 40], ['שעות', 3.5]], array_map(fn (array $row): array => array_pad($row, 2, ''), array_slice($rows['טופס'], 0, 5)));
        $this->assertStringNotContainsString('<autoFilter', $form);
        $this->assertStringContainsString('<autoFilter ref="A1:A2"/>', $list);
        $this->assertStringContainsString('horizontal="right"', $styles);
    }

    public function test_a_phone_is_shown_with_a_dash_and_other_texts_stay(): void
    {
        $shown = [
            '0531234567' => '053-1234567', '053-1234567' => '053-1234567', '+972 53 1234567' => '053-1234567', '531234567' => '053-1234567',
            '0771234567' => '077-1234567', '031234567' => '03-1234567', '086123456' => '08-6123456',
            '05312345' => '05312345', '1234567890' => '1234567890', 'שלוחה 0531234567' => 'שלוחה 0531234567', '' => '',
        ];

        foreach ($shown as $stored => $text) {
            $this->assertSame($text, PhoneNumber::display((string) $stored), (string) $stored);
        }

        $this->assertSame('', PhoneNumber::display(null));
    }
}
