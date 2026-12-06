<?php

namespace App\Exports\Reports;

use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class ReportValue
{
    public function __construct(public readonly string $timezone, public readonly string $currency, public readonly string $locale) {}

    public function dateFormat(bool $time = false): string
    {
        return ($this->locale === 'en' ? 'mm/dd/yyyy' : 'dd/mm/yyyy').($time ? ' hh:mm' : '');
    }

    public function format(string $type): ?string
    {
        return match ($type) {
            'money' => '"'.$this->currency.'" #,##0.00;[Red]-"'.$this->currency.'" #,##0.00',
            'integer' => '#,##0',
            'reference' => '"#"0',
            'inventory' => '#,##0.000',
            'decimal', 'seconds' => '0.00',
            'percent' => '0.00%',
            'date' => $this->dateFormat(),
            'datetime' => $this->dateFormat(true),
            default => null,
        };
    }

    public function convert(mixed $value, string $type): mixed
    {
        if ($type === 'scope' && $value === null) {
            return __('Orden completa');
        }
        if ($value === null || $value === '') {
            return null;
        }

        return match ($type) {
            'money', 'integer', 'inventory', 'decimal', 'reference' => $this->number($value),
            // Services express rates as 12.34, while Excel stores 0.1234.
            'percent' => is_numeric($value) ? (float) $value / 100 : $value,
            'seconds' => is_numeric($value) ? (float) $value / 3600 : $value,
            'date' => Date::dateTimeToExcel(CarbonImmutable::createFromFormat('!Y-m-d', $value, $this->timezone)),
            'datetime' => Date::dateTimeToExcel(CarbonImmutable::parse($value, config('app.timezone'))->setTimezone($this->timezone)),
            'boolean' => $value ? __('Activo') : __('Inactivo'),
            'scope' => __('Partida').' #'.$value,
            'snapshot' => $this->snapshot($value),
            'status', 'source', 'platform', 'role', 'action', 'payment', 'service', 'payment_status', 'station', 'movement', 'reason', 'kind', 'unit' => self::label($type, (string) $value),
            default => (string) $value,
        };
    }

    private function number(mixed $value): int|float|string
    {
        // Excel only preserves 15 significant digits; never silently lose larger identifiers or amounts.
        if (! is_numeric($value) || strlen(ltrim(str_replace(['-', '.', ','], '', (string) $value), '0')) > 15) {
            return (string) $value;
        }

        return str_contains((string) $value, '.') ? (float) $value : (int) $value;
    }

    public static function label(string $type, string $value): string
    {
        $labels = [
            'status' => ['open' => 'Abierta', 'sent' => 'Enviada', 'closed' => 'Cerrada', 'cancelled' => 'Cancelada', 'pending' => 'Pendiente', 'in_preparation' => 'En preparación', 'ready' => 'Listo', 'active' => 'Activo', 'suspended' => 'Suspendido'],
            'source' => ['pos' => 'Punto de venta', 'customer_app' => 'App del Cliente'],
            'payment' => ['cash' => 'Efectivo', 'card' => 'Tarjeta', 'transfer' => 'Transferencia', 'online' => 'Pedidos en línea'],
            'service' => ['dine_in' => 'Comer aquí', 'takeout' => 'Para llevar', 'delivery' => 'A domicilio'],
            'role' => ['admin' => 'Administrador', 'waiter' => 'Mesero', 'chef' => 'Chef', 'super_admin' => 'Super Administrador', 'customer' => 'Cliente'],
            'station' => ['none' => 'Sin preparación', 'kitchen' => 'Cocina', 'bar' => 'Bar'],
            'action' => ['create' => 'Creación', 'edit' => 'Edición', 'price_change' => 'Cambio de precio', 'activate' => 'Activación', 'deactivate' => 'Desactivación', 'delete' => 'Eliminación'],
            'payment_status' => ['pending' => 'Pendiente', 'authorized' => 'Autorizado', 'captured' => 'Capturado', 'voided' => 'Anulado', 'refund_pending' => 'Reembolso pendiente', 'refunded' => 'Reembolsado', 'refund_failed' => 'Reembolso fallido'],
            'platform' => ['ubereats' => 'Uber Eats', 'doordash' => 'DoorDash', 'didi' => 'DiDi Food', 'rappi' => 'Rappi', 'grubhub' => 'Grubhub', 'other' => 'Otra plataforma'],
            'movement' => ['cash_in' => 'Entrada', 'cash_out' => 'Salida'],
            'reason' => ['minor_purchase' => 'Compra menor', 'salary_advance' => 'Adelanto de salario', 'salary_payment' => 'Pago de salario', 'payroll' => 'Pago de nómina', 'other' => 'Otro'],
            'kind' => ['discount' => 'Descuento', 'courtesy' => 'Cortesía'],
            'unit' => ['g' => 'g', 'kg' => 'kg', 'oz' => 'oz', 'lb' => 'lb', 'ml' => 'ml', 'l' => 'l', 'fl_oz' => 'Onza líquida', 'gal' => 'Galón', 'pza' => 'Pieza'],
        ];

        return __($labels[$type][$value] ?? $value);
    }

    private function snapshot(array $value): string
    {
        $fields = [
            'category_id' => ['Categoría', 'reference'], 'name' => ['Nombre', 'text'],
            'sale_price' => ['Precio de venta', 'money'], 'description' => ['Descripción', 'text'],
            'image_url' => ['Imagen', 'text'], 'legal_age_required' => ['Requiere edad legal', 'yes_no'],
            'preparation_station' => ['Estación de preparación', 'station'], 'active' => ['Estado', 'boolean'],
        ];
        $lines = [];
        foreach ($value as $key => $raw) {
            [$label, $type] = $fields[$key] ?? [str_replace('_', ' ', $key), 'text'];
            $display = match (true) {
                $raw === null => __('Sin valor'),
                $type === 'yes_no' => $raw ? __('Sí') : __('No'),
                $type === 'money' => $raw.' '.$this->currency,
                $type === 'reference' => '#'.$raw,
                is_array($raw) => json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                default => $this->convert($raw, $type),
            };
            $lines[] = __($label).': '.$display;
        }

        return implode("\n", $lines);
    }
}
