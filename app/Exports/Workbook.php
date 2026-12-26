<?php

declare(strict_types=1);

namespace App\Exports;

use Closure;
use DateTimeInterface;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

final class Workbook
{
    public const WORKING_FOLDER = 'app/private/exports';

    private const AMOUNT_FORMAT = '#,##0.00\ "Kč"';

    private const DATE_FORMAT = 'd\.\ m\.\ yyyy';

    private const FONT_NAME = 'Calibri';

    private const FONT_SIZE = 11;

    private const HEADER_BACKGROUND = 'E2E8F0';

    private const HALERU_PER_KORUNA = 100;

    private const FIRST_ROW_BELOW_HEADER = 2;

    private bool $hasSheet = false;

    private function __construct(private readonly Writer $writer) {}

    /**
     * @param  Closure(self): void  $fill
     */
    public static function render(Closure $fill): string
    {
        $folder = storage_path(self::WORKING_FOLDER.'/'.Str::uuid());
        $path = $folder.'/export.xlsx';

        File::ensureDirectoryExists($folder);

        try {
            $writer = new Writer(new Options(FALLBACK_STYLE: self::style(), tempFolder: $folder));

            try {
                $writer->openToFile($path);
                $fill(new self($writer));
            } finally {
                $writer->close();
            }

            return File::get($path);
        } finally {
            File::deleteDirectory($folder);
        }
    }

    /**
     * @param  non-empty-list<int>  $columnWidths
     */
    public function sheet(string $name, array $columnWidths): void
    {
        $sheet = $this->hasSheet ? $this->writer->addNewSheetAndMakeItCurrent() : $this->writer->getCurrentSheet();
        $sheet->setName($name);
        $this->hasSheet = true;

        foreach ($columnWidths as $index => $width) {
            $sheet->setColumnWidth($width, $index + 1);
        }
    }

    public function filterableTable(int $columns, int $rows): void
    {
        $this->writer->getCurrentSheet()
            ->setSheetView(new SheetView(freezeRow: self::FIRST_ROW_BELOW_HEADER))
            ->setAutoFilter(new AutoFilter(0, 1, $columns - 1, $rows + 1));
    }

    public function row(Cell ...$cells): void
    {
        $this->writer->addRow(new Row(array_values($cells)));
    }

    public function headings(string ...$labels): void
    {
        $style = self::style(bold: true, background: self::HEADER_BACKGROUND);

        $this->row(...array_map(fn (string $label): Cell => new StringCell($label, $style), array_values($labels)));
    }

    public function blankRow(): void
    {
        $this->row();
    }

    public static function text(?string $value, bool $bold = false): Cell
    {
        return $value === null || $value === ''
            ? new EmptyCell(null)
            : new StringCell($value, self::style($bold));
    }

    public static function amount(?int $haler, bool $bold = false): Cell
    {
        return $haler === null
            ? new EmptyCell(null)
            : new NumericCell($haler / self::HALERU_PER_KORUNA, self::style($bold, self::AMOUNT_FORMAT));
    }

    public static function date(DateTimeInterface $date): Cell
    {
        return new DateTimeCell($date, self::style(format: self::DATE_FORMAT));
    }

    private static function style(bool $bold = false, ?string $format = null, ?string $background = null): Style
    {
        return new Style(
            fontBold: $bold,
            fontSize: self::FONT_SIZE,
            fontName: self::FONT_NAME,
            backgroundColor: $background,
            format: $format,
        );
    }
}
