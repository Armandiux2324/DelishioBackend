<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ReportSheet extends DefaultValueBinder implements FromArray, WithCustomValueBinder, WithStrictNullComparison, WithStyles, WithTitle
{
    public function __construct(
        private readonly string $name,
        private readonly array $rows,
        private readonly array $formats,
        private readonly array $widths,
        private readonly ?int $headingRow = null,
        private readonly ?int $totalRow = null,
        private readonly array $sections = [],
        private readonly array $mergedRows = [1, 2],
    ) {}

    public function title(): string
    {
        return $this->name;
    }

    public function array(): array
    {
        return $this->rows;
    }

    public function styles(Worksheet $sheet): array
    {
        $lastColumn = Coordinate::stringFromColumnIndex(max(2, count($this->widths)));
        $lastRow = count($this->rows);
        $sheet->getStyle('A1:'.$lastColumn.$lastRow)->applyFromArray([
            'font' => ['name' => 'Calibri', 'size' => 11, 'color' => ['rgb' => '000000']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $sheet->getDefaultRowDimension()->setRowHeight($this->headingRow === null ? 14.4 : 22.05);
        foreach ($this->mergedRows as $row) {
            $sheet->mergeCells('A'.$row.':'.$lastColumn.$row);
        }
        $sheet->getStyle('A1:'.$lastColumn.'1')->applyFromArray([
            'font' => ['size' => 18, 'bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '233347']],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(42);
        $sheet->getStyle('A2')->getFont()->setBold(true)->setSize(13)->getColor()->setRGB('233347');
        $sheet->getRowDimension(2)->setRowHeight(14.4);
        if ($this->headingRow !== null) {
            for ($row = 3; $row < $this->headingRow; $row++) {
                if (isset($this->rows[$row - 1][1])) {
                    if (count($this->widths) > 2) {
                        $sheet->mergeCells('B'.$row.':'.$lastColumn.$row);
                    }
                    $sheet->getRowDimension($row)->setRowHeight(30);
                }
            }
        }
        foreach ($this->widths as $index => $minimum) {
            $length = count($this->widths) === 2 && $index === 1 ? max(39, $minimum) : $minimum;
            foreach (array_slice($this->rows, $this->headingRow !== null ? $this->headingRow - 1 : 7) as $row) {
                $cell = $row[$index] ?? '';
                if (is_string($cell)) {
                    $length = max($length, min(60, mb_strlen($cell) + 2));
                }
            }
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($index + 1))->setWidth(min(60, $length));
        }
        if ($this->headingRow !== null) {
            foreach (array_slice($this->rows, $this->headingRow, null, true) as $index => $row) {
                $lines = 1;
                foreach ($row as $column => $cell) {
                    if (is_string($cell)) {
                        $width = max(1, $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($column + 1))->getWidth() - 2);
                        $wrapped = array_sum(array_map(fn ($line) => max(1, (int) ceil(mb_strlen($line) / $width)), explode("\n", $cell)));
                        $lines = max($lines, $wrapped);
                    }
                }
                $sheet->getRowDimension($index + 1)->setRowHeight(min(409, max(22.05, $lines * 15)));
            }
        }
        foreach ($this->formats as $address => $format) {
            $sheet->getStyle($address)->getNumberFormat()->setFormatCode($format);
            $sheet->getStyle($address)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }
        if ($this->headingRow === null) {
            $sheet->getStyle('B3:B'.$lastRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        } else {
            $sheet->getStyle('B3:'.$lastColumn.($this->headingRow - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
        }
        foreach ($this->rows as $index => $values) {
            if (count(array_filter($values, fn ($value) => $value !== null && $value !== '')) === 0) {
                $row = $index + 1;
                $sheet->mergeCells('A'.$row.':'.$lastColumn.$row);
                $sheet->getRowDimension($row)->setRowHeight(14.4);
            }
        }
        foreach ($this->sections as $row) {
            $sheet->mergeCells('A'.$row.':'.$lastColumn.$row);
            $this->band($sheet, $row, $lastColumn);
        }
        if ($this->headingRow !== null) {
            $this->band($sheet, $this->headingRow, $lastColumn);
            $sheet->getRowDimension($this->headingRow)->setRowHeight(36);
            $end = $this->totalRow !== null ? $this->totalRow - 1 : $lastRow;
            $sheet->setAutoFilter('A'.$this->headingRow.':'.$lastColumn.$end);
            $sheet->freezePane('A'.($this->headingRow + 1));
        } else {
            $sheet->freezePane('A8');
            $sheet->getRowDimension($lastRow)->setRowHeight(90);
        }
        if ($this->totalRow !== null) {
            $this->band($sheet, $this->totalRow, $lastColumn);
            $sheet->getStyle('A'.$this->totalRow.':'.$lastColumn.$this->totalRow)->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN);
        }
        foreach ([...$this->mergedRows, ...$this->sections] as $row) {
            $sheet->getStyle('A'.$row.':'.$lastColumn.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
        }
        $sheet->getStyle('A1:'.$lastColumn.$lastRow)->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '000000']]],
        ], false);
        $sheet->setShowGridlines(true);
        $sheet->setPrintGridlines(false);
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToPage(true)->setFitToWidth(1)->setFitToHeight(0)
            ->setRowsToRepeatAtTopByStartAndEnd($this->headingRow ?? 1, $this->headingRow ?? 2)
            ->setPrintArea('A1:'.$lastColumn.$lastRow);
        $sheet->getHeaderFooter()->setOddFooter('&L'.$this->name.'&R&P / &N');

        return [];
    }

    private function band(Worksheet $sheet, int $row, string $lastColumn): void
    {
        $sheet->getStyle('A'.$row.':'.$lastColumn.$row)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => '233347']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E9EEF4']],
        ]);
    }

    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (is_string($value) || (is_int($value) && strlen(ltrim((string) $value, '-')) > 15)) {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }
}
