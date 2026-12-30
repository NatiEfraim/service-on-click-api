<?php

namespace App\Support;

use Carbon\CarbonInterface;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\Common\Entity\Sheet;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

final class ExcelWorkbook
{
    private const NAME_LENGTH = 31;

    private const MOMENT_FORMAT = 'yyyy-mm-dd hh:mm';

    private const DAY_FORMAT = 'yyyy-mm-dd';

    private const DECIMAL_FORMAT = '0.0';

    private readonly Writer $writer;

    private readonly Style $text;

    private readonly Style $longText;

    private readonly Style $moment;

    private readonly Style $day;

    private readonly Style $decimal;

    private readonly Style $section;

    private array $sheets = [];

    public function __construct(string $path, private readonly \DateTimeZone $timezone)
    {
        $style = fn (?string $format = null, bool $wrap = false): Style => new Style(
            fontSize: Options::DEFAULT_FONT_SIZE,
            fontName: Options::DEFAULT_FONT_NAME,
            cellVerticalAlignment: CellVerticalAlignment::TOP,
            shouldWrapText: $wrap,
            format: $format,
        );

        $this->text = $style();
        $this->longText = $style(wrap: true);
        $this->moment = $style(self::MOMENT_FORMAT);
        $this->day = $style(self::DAY_FORMAT);
        $this->decimal = $style(self::DECIMAL_FORMAT);
        $this->section = new Style(
            fontBold: true,
            fontSize: Options::DEFAULT_FONT_SIZE,
            fontName: Options::DEFAULT_FONT_NAME,
            cellAlignment: CellAlignment::RIGHT,
            backgroundColor: 'DDEBF7',
        );

        $this->writer = new Writer(new Options());
        $this->writer->openToFile($path);
    }

    public function addSheet(string|int $key, string $name, array $columns, bool $keepFirstColumn = false, bool $isForm = false): void
    {
        $sheet = $this->sheets === [] ? $this->writer->getCurrentSheet() : $this->writer->addNewSheetAndMakeItCurrent();
        $sheet->setName($this->freeName($name));
        $sheet->setSheetView(new SheetView(rightToLeft: true, freezeRow: 2, freezeColumn: $keepFirstColumn ? 'B' : 'A'));

        foreach (array_values($columns) as $index => [, $width]) {
            $sheet->setColumnWidth($width, $index + 1);
        }

        $this->sheets[$key] = ['sheet' => $sheet, 'columns' => $columns, 'is_form' => $isForm];
        $this->writer->addRow($this->headingRow($columns));
    }

    public function addRow(string|int $key, array $record): void
    {
        ['sheet' => $sheet, 'columns' => $columns, 'is_form' => $isForm] = $this->sheets[$key];

        $cells = array_map(
            fn (string $column, array $definition): Cell => $this->cell($record[$column] ?? null, $definition[2] ?? false),
            array_keys($columns),
            array_values($columns),
        );

        $this->writer->setCurrentSheet($sheet);
        $this->writer->addRow(new Row($isForm ? array_map($this->besideItsLabel(...), $cells) : $cells));
    }

    public function addSection(string|int $key, string $title): void
    {
        ['sheet' => $sheet, 'columns' => $columns] = $this->sheets[$key];

        $this->writer->setCurrentSheet($sheet);
        $this->writer->addRow(new Row([
            new Cell\StringCell($title, $this->section),
            ...array_fill(0, count($columns) - 1, new Cell\EmptyCell(null, $this->section)),
        ]));
    }

    public function close(): void
    {
        foreach ($this->sheets as ['sheet' => $sheet, 'columns' => $columns, 'is_form' => $isForm]) {
            if (!$isForm) {
                $sheet->setAutoFilter(new AutoFilter(0, 1, count($columns) - 1, $sheet->getWrittenRowCount()));
            }
        }

        $this->writer->close();
    }

    private function headingRow(array $columns): Row
    {
        $style = new Style(
            fontBold: true,
            fontSize: Options::DEFAULT_FONT_SIZE,
            fontColor: Color::WHITE,
            fontName: Options::DEFAULT_FONT_NAME,
            cellAlignment: CellAlignment::CENTER,
            shouldWrapText: true,
            backgroundColor: '1F4E78'
        );

        return new Row(
            array_map(fn (array $column): Cell => new Cell\StringCell($column[0], $style), array_values($columns)),
            height: 22
        );
    }

    private function cell(mixed $value, bool $isLongText): Cell
    {
        return match (true) {
            $value instanceof CarbonInterface => new Cell\DateTimeCell($value->toImmutable()->setTimezone($this->timezone), $this->moment),
            $value instanceof \DateTimeInterface => new Cell\DateTimeCell($value, $this->day),
            is_int($value) => new Cell\NumericCell($value, $this->text),
            is_float($value) => new Cell\NumericCell($value, $this->decimal),
            $value === null || $value === '' => new Cell\EmptyCell(null),
            default => new Cell\StringCell((string) $value, $isLongText ? $this->longText : $this->text),
        };
    }

    private function besideItsLabel(Cell $cell): Cell
    {
        return $cell->style === null ? $cell : $cell->withStyle($cell->style->withCellAlignment(CellAlignment::RIGHT));
    }

    private function freeName(string $name): string
    {
        $clean = trim(preg_replace('~[\\\\/?*:\[\]\']+~u', ' ', $name)) ?: 'גיליון';
        $taken = array_map(fn (array $sheet): string => mb_strtolower($sheet['sheet']->getName()), $this->sheets);
        $free = mb_substr($clean, 0, self::NAME_LENGTH);

        for ($copy = 2; in_array(mb_strtolower($free), $taken, true); $copy++) {
            $free = mb_substr($clean, 0, self::NAME_LENGTH - strlen(" {$copy}")) . " {$copy}";
        }

        return $free;
    }
}
