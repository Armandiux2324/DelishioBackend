<?php

namespace App\Exports;

use App\Exports\Reports\ReportValue;
use Carbon\CarbonImmutable;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

class ReportWorkbook implements Export, WithMultipleSheets
{
    public function __construct(private readonly array $data, private readonly array $definition, private readonly array $context) {}

    public function sheets(): array
    {
        $previous = app()->getLocale();
        app()->setLocale($this->context['locale']);
        try {
            $data = json_decode(json_encode($this->data, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            $value = new ReportValue($this->context['timezone'], $this->context['currency'], $this->context['locale']);
            [$metadata, $formats] = $this->metadata($data, $value);
            $rows = $metadata;
            $sections = [];
            foreach ($this->definition['summary'] as $title => $metrics) {
                $rows[] = [__($title)];
                $sections[] = count($rows);
                foreach ($metrics as $metric) {
                    $raw = data_get($data, $metric['path']);
                    $rows[] = [__($metric['label']).($metric['type'] === 'seconds' ? ' ('.__('horas').')' : ''), $value->convert($raw, $metric['type'])];
                    if ($format = $value->format($metric['type'])) {
                        $formats['B'.count($rows)] = $format;
                    }
                }
                $rows[] = [null];
            }
            $rows[] = [__($this->definition['note'])];
            $names = [__('Resumen')];
            $sheets = [new ReportSheet($names[0], $rows, $formats, [55, 39], sections: $sections, mergedRows: [1, 2, count($rows)])];

            foreach ($this->definition['tables'] as $table) {
                $records = $this->records($data, $table);
                $columns = $table['columns'];
                $converted = array_map(fn (array $record) => array_map(
                    fn (array $column) => $value->convert(data_get($record, $column['path']), $column['type']), $columns,
                ), $records);
                $parts = array_fill(0, count($columns), 1);
                foreach ($converted as $record) {
                    foreach ($record as $index => $cell) {
                        if (is_string($cell)) {
                            $parts[$index] = max($parts[$index], (int) ceil(mb_strlen($cell) / 16000));
                        }
                    }
                }
                $headings = $widths = $types = [];
                foreach ($columns as $index => $column) {
                    for ($part = 1; $part <= $parts[$index]; $part++) {
                        $headings[] = __($column['label']).($column['type'] === 'money' ? ' ('.$value->currency.')' : ($column['type'] === 'seconds' ? ' ('.__('horas').')' : ''))
                            .($parts[$index] > 1 ? ' — '.__('parte :number', ['number' => $part]) : '');
                        $widths[] = $column['width'];
                        $types[] = $column['type'];
                    }
                }
                $rows = [...$metadata, $headings];
                $headingRow = count($rows);
                $tableFormats = $formats;
                foreach ($converted as $record) {
                    $line = [];
                    foreach ($record as $index => $cell) {
                        // Keep every character of long audit values, including multibyte text.
                        $chunks = is_string($cell) ? mb_str_split($cell, 16000) : [$cell];
                        array_push($line, ...array_pad($chunks, $parts[$index], null));
                    }
                    $rows[] = $line;
                    foreach ($types as $index => $type) {
                        if ($format = $value->format($type)) {
                            $tableFormats[Coordinate::stringFromColumnIndex($index + 1).count($rows)] = $format;
                        }
                    }
                }
                $totalRow = null;
                $totals = [];
                $index = 0;
                foreach ($columns as $columnIndex => $column) {
                    $total = isset($column['total']) ? data_get($data, $column['total']) : null;
                    $totals[$index] = $value->convert($total, $column['type']);
                    $index += $parts[$columnIndex];
                }
                $count = isset($table['count']) ? data_get($data, $table['count']) : null;
                if ($count !== null || count(array_filter($totals, fn ($total) => $total !== null)) > 0) {
                    $line = array_fill(0, count($headings), null);
                    foreach ($totals as $index => $total) {
                        $line[$index] = $total;
                    }
                    $line[0] = __('Total').($count !== null ? ' ('.$count.')' : '');
                    $rows[] = $line;
                    $totalRow = count($rows);
                    foreach ($types as $index => $type) {
                        if ($format = $value->format($type)) {
                            $tableFormats[Coordinate::stringFromColumnIndex($index + 1).$totalRow] = $format;
                        }
                    }
                }
                $name = mb_substr(preg_replace('~[\\\\/?:*\[\]]~u', ' ', __($table['name'])), 0, 31);
                $base = $name;
                for ($number = 2; in_array($name, $names, true); $number++) {
                    $name = mb_substr($base, 0, 27).' '.$number;
                }
                $names[] = $name;
                $sheets[] = new ReportSheet($name, $rows, $tableFormats, $widths, $headingRow, $totalRow);
            }

            return $sheets;
        } finally {
            app()->setLocale($previous);
        }
    }

    private function metadata(array $data, ReportValue $value): array
    {
        $filters = $data['filters'] ?? [];
        $from = $data['from'] ?? $filters['from'] ?? null;
        $to = $data['to'] ?? $filters['to'] ?? null;
        $displayDate = fn (string $date) => CarbonImmutable::parse($date)->format($value->locale === 'en' ? 'm/d/Y' : 'd/m/Y');
        $rows = [
            [__($this->definition['title'])],
            [$this->context['restaurant']],
            [__('Periodo'), $from && $to ? $displayDate($from).' — '.$displayDate($to) : __('Sin filtro de fecha')],
            [__('Generado el'), $value->convert($this->context['generated_at'], 'datetime')],
            [__('Zona horaria'), $value->timezone],
            [__('Moneda'), $value->currency],
        ];
        $queryTimezone = $data['timezone'] ?? $filters['timezone'] ?? null;
        if ($queryTimezone && $queryTimezone !== $value->timezone) {
            $rows[] = [__('Zona horaria del periodo'), $queryTimezone];
        }
        $filterLabels = ['type' => 'Tipo de órdenes', 'from_time' => 'Hora inicial', 'to_time' => 'Hora final',
            'cash_register_id' => 'Caja', 'employee_id' => 'Empleado', 'role' => 'Rol',
            'super_category_id' => 'Súper categoría', 'category_id' => 'Categoría', 'modifier' => 'Modificador',
            'menu_item_id' => 'Elemento del menú', 'inventory_item_id' => 'Ingrediente'];
        foreach ($filterLabels as $key => $label) {
            $filter = $data[$key] ?? $filters[$key] ?? null;
            if ($filter === null || $filter === '') {
                continue;
            }
            $display = match ($key) {
                'type' => __(['paid' => 'Pagadas', 'open' => 'Abiertas', 'online' => 'En línea'][$filter] ?? $filter),
                'role' => ReportValue::label('role', $filter),
                default => $this->filterLabel($data, $key, $filter),
            };
            $rows[] = [__($label), $display];
        }
        $rows[] = [null];

        return [$rows, ['B4' => $value->dateFormat(true)]];
    }

    private function filterLabel(array $data, string $key, mixed $filter): string
    {
        if (! str_ends_with($key, '_id')) {
            return (string) $filter;
        }
        $sources = match ($key) {
            'employee_id' => [['employees', 'employee_id', 'employee_name'], ['shifts', 'employee_id', 'employee_name'], ['products', 'employee_id', 'employee_name'], ['entries', 'employee_id', 'employee_name']],
            'menu_item_id' => [['products', 'menu_item_id', 'menu_item_name'], ['entries', 'menu_item_id', 'menu_item_name']],
            'inventory_item_id' => [['items', 'id', 'name'], ['losses', 'inventory_item_id', 'name']],
            'category_id' => [['products', 'category.id', 'category.name']],
            'super_category_id' => [['products', 'super_category.id', 'super_category.name']],
            default => [],
        };
        foreach ($sources as [$list, $id, $label]) {
            foreach (data_get($data, $list, []) as $record) {
                if ((string) data_get($record, $id) === (string) $filter && data_get($record, $label) !== null) {
                    return (string) data_get($record, $label);
                }
            }
        }

        return '#'.$filter;
    }

    private function records(array $data, array $table): array
    {
        $records = data_get($data, $table['path'], []);

        return match ($table['mode']) {
            'cancellations' => array_map(fn ($record) => [...$record,
                'reported_at' => $record['cancelled_at'] ?? $record['created_at'],
                'date_basis' => isset($record['cancelled_at']) ? __('Fecha de cancelación') : __('Fecha de creación (registro antiguo)'),
            ], $records),
            'payments' => array_map(fn ($key, $record) => ['type' => $key, ...$record], array_keys($records), array_values($records)),
            'actions' => array_map(fn ($key, $count) => ['action' => $key, 'count' => $count], array_keys($records), array_values($records)),
            'shifts' => array_merge([], ...array_map(fn ($employee) => $employee['shifts'], $records)),
            default => $records,
        };
    }
}
