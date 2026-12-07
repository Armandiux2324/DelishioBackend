<?php

use App\Exports\Reports\ReportExportRegistry;
use App\Exports\ReportWorkbook;
use App\Models\Employee;
use App\Models\ExternalPlatformSale;
use App\Models\InventoryItem;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Restaurant;
use App\Models\User;
use App\Models\WorkShift;
use App\Support\RestaurantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Maatwebsite\Excel\Excel as Writer;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $creator = User::factory()->create(['user_type' => 'super_admin']);
    $this->admins = collect(['A', 'B'])->map(function (string $name) use ($creator) {
        $restaurant = Restaurant::create(['name' => $name, 'created_by_user_id' => $creator->id, 'currency' => 'USD', 'timezone' => 'America/Mexico_City']);

        $user = app(RestaurantContext::class)->run($restaurant, fn () => Employee::factory()->create(['role' => 'admin']))->user;
        $user->forceFill(['locale' => 'es'])->save();

        return $user;
    });
    $this->actingAs($this->admins[0], 'sanctum');
});

function xlsxReportUrl(string $report, array $filters = []): string
{
    return '/api/v1/admin/reports/'.$report.'?'.http_build_query(['format' => 'xlsx', ...$filters]);
}

function readReportXlsx(TestResponse $response, string $report): Spreadsheet
{
    $response->assertOk()->assertDownload($report.'.xlsx')
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
    $path = $response->baseResponse->getFile()->getPathname();
    try {
        return IOFactory::createReader('Xlsx')->load($path);
    } finally {
        unlink($path);
    }
}

function xlsxReportSummary(Spreadsheet $workbook): array
{
    return array_column($workbook->getSheetByName('Resumen')->toArray(null, false, false), 1, 0);
}

function xlsxReportColumn(Worksheet $sheet, string $field): array
{
    [$start, $end] = Coordinate::rangeBoundaries($sheet->getAutoFilter()->getRange());
    $rows = $sheet->toArray(null, false, false);
    $headings = $rows[$start[1] - 1];
    $index = array_search($field, $headings, true);
    expect($index, json_encode($headings))->not->toBeFalse();

    return array_column(array_slice($rows, $start[1], $end[1] - $start[1]), $index);
}

function xlsxReportCell(Worksheet $sheet, string $label, int $record = 0): Cell
{
    [$start] = Coordinate::rangeBoundaries($sheet->getAutoFilter()->getRange());
    $headings = $sheet->toArray(null, false, false)[$start[1] - 1];
    $index = array_search($label, $headings, true);
    expect($index)->not->toBeFalse();

    return $sheet->getCell(Coordinate::stringFromColumnIndex($index + 1).($start[1] + $record + 1));
}

test('every administrative report returns a readable workbook', function (string $report, array $filters = []) {
    $workbook = readReportXlsx($this->getJson(xlsxReportUrl($report, $filters)), $report);
    expect($workbook->getSheetByName('Resumen')->getCell('A1')->getValue())->toBe(ReportExportRegistry::get($report)['title']);
    foreach ($workbook->getAllSheets() as $sheet) {
        expect($sheet->getShowGridlines())->toBeTrue()
            ->and($sheet->getStyle('A1')->getFill()->getStartColor()->getRGB())->toBe('233347')
            ->and($sheet->getStyle('A1')->getFont()->getColor()->getRGB())->toBe('FFFFFF')
            ->and($sheet->getStyle('A1')->getFont()->getName())->toBe('Calibri');
        [$first, $last] = Coordinate::rangeBoundaries($sheet->getPageSetup()->getPrintArea());
        foreach ($sheet->getRowIterator($first[1], $last[1]) as $row) {
            foreach ($row->getCellIterator(Coordinate::stringFromColumnIndex($first[0]), Coordinate::stringFromColumnIndex($last[0])) as $cell) {
                $borders = $cell->getStyle()->getBorders();
                foreach ([$borders->getTop(), $borders->getBottom(), $borders->getLeft(), $borders->getRight()] as $border) {
                    $this->assertSame('thin', $border->getBorderStyle(), $sheet->getTitle().' '.$cell->getCoordinate());
                    expect($border->getColor()->getRGB())->toBe('000000');
                }
            }
        }
        expect(mb_strlen($sheet->getTitle()))->toBeLessThanOrEqual(31)
            ->and($sheet->getPageSetup()->getOrientation())->toBe('landscape')
            ->and($sheet->getPageSetup()->getFitToWidth())->toBe(1);
        if ($range = $sheet->getAutoFilter()->getRange()) {
            [$start] = Coordinate::rangeBoundaries($range);
            foreach ($sheet->toArray(null, false, false)[$start[1] - 1] as $heading) {
                expect($heading)->toBeString()->not->toContain('_')->not->toContain('.');
            }
            expect($sheet->getFreezePane())->toBe('A'.($start[1] + 1))
                ->and($sheet->getPageSetup()->getRowsToRepeatAtTop())->toBe([$start[1], $start[1]]);
        }
    }
})->with(function () {
    $dates = ['from' => '2026-11-06', 'to' => '2026-11-06'];

    return [
        ['payment-transactions', $dates], ['orders', $dates + ['type' => 'paid']], ['tax-associations'],
        ['sales-summary', $dates], ['products', $dates], ['courtesies', $dates], ['discounts', $dates],
        ['profit-margins', $dates], ['taxes-and-exemptions', $dates], ['tips', $dates], ['cancellations', $dates],
        ['external-platform-sales', $dates], ['employee-product-sales', $dates], ['work-shifts', $dates],
        ['payroll', $dates], ['sales-vs-labor', $dates], ['cash-closures', $dates], ['menu-audit', $dates],
        ['inventory-value'], ['inventory-losses', $dates],
    ];
});

test('payment totals are numeric and respect date and tenant filters', function () {
    foreach ([$this->admins[0], $this->admins[1]] as $admin) {
        $this->actingAs($admin, 'sanctum');
        foreach (['2026-11-06 23:59:59', '2026-11-07 00:00:00'] as $date) {
            $order = Order::factory()->create(['waiter_employee_id' => null, 'cash_register_id' => null,
                'status' => 'closed', 'closed_at' => $date]);
            $order->payments()->create(['method' => 'cash', 'amount' => '26.75']);
            $order->payments()->create(['method' => 'card', 'amount' => '12.05', 'surcharge_amount' => '0.15']);
        }
    }

    $report = 'payment-transactions';
    $workbook = readReportXlsx($this->actingAs($this->admins[0], 'sanctum')->getJson(
        xlsxReportUrl($report, ['from' => '2026-11-06', 'to' => '2026-11-06']),
    ), $report);
    $summary = xlsxReportSummary($workbook);
    expect($summary['Transacciones'], json_encode($summary))->toBe(2)
        ->and($summary['Total cobrado'])->toBe(38.95)
        ->and($summary['Ajuste por tarjeta'])->toBe(0.15);
    $payments = $workbook->getSheetByName('Transacciones por tipo de pago');
    expect(xlsxReportColumn($payments, 'Tipo de pago'))->toBe(['Efectivo', 'Tarjeta', 'Transferencia', 'Pedidos en línea'])
        ->and(xlsxReportColumn($payments, 'Monto base (USD)'))->toEqual([26.75, 12.05, 0, 0]);
});

test('orders and tax associations export all rows independently of the JSON page', function () {
    $this->travelTo(now()->setDate(2026, 11, 6)->startOfDay());
    $local = Order::factory()->count(21)->create(['waiter_employee_id' => null, 'cash_register_id' => null]);
    Order::factory()->create(['waiter_employee_id' => null, 'cash_register_id' => null, 'status' => 'cancelled']);
    $items = MenuItem::factory()->count(21)->create();
    $this->actingAs($this->admins[1], 'sanctum');
    Order::factory()->create(['waiter_employee_id' => null, 'cash_register_id' => null]);
    MenuItem::factory()->create();
    $this->actingAs($this->admins[0], 'sanctum');

    $filters = ['from' => '2026-11-06', 'to' => '2026-11-06', 'type' => 'open', 'page' => 2];
    $this->getJson('/api/v1/admin/reports/orders?'.http_build_query($filters))->assertOk()->assertJsonCount(1, 'data');
    $orders = readReportXlsx($this->getJson(xlsxReportUrl('orders', $filters)), 'orders');
    expect(xlsxReportColumn($orders->getSheetByName('Órdenes del periodo'), 'Orden'))->toBe($local->pluck('id')->reverse()->values()->all());
    $this->getJson('/api/v1/admin/reports/tax-associations?page=2')->assertOk()->assertJsonCount(1, 'data');
    $taxes = readReportXlsx($this->getJson(xlsxReportUrl('tax-associations', ['page' => 2])), 'tax-associations');
    expect(collect(xlsxReportColumn($taxes->getSheetByName('Impuestos por elemento del menú'), 'Elemento del menú'))->sort()->values()->all())
        ->toBe($items->pluck('name')->sort()->values()->all());
});

test('inventory filters are tenant scoped and formula-like text remains literal', function () {
    $item = InventoryItem::factory()->create(['name' => '=1+1', 'current_stock' => '3.000', 'unit_cost' => '2.1250']);
    InventoryItem::factory()->create();
    $this->actingAs($this->admins[1], 'sanctum');
    $foreign = InventoryItem::factory()->create();
    $this->actingAs($this->admins[0], 'sanctum');
    $report = 'inventory-value';
    $workbook = readReportXlsx($this->getJson(xlsxReportUrl($report, ['inventory_item_id' => $item->id])), $report);

    $items = $workbook->getSheetByName('Existencias y valoración actual');
    $name = xlsxReportCell($items, 'Elemento del inventario');
    expect($name->getValue())->toBe('=1+1')->and($name->getDataType())->toBe(DataType::TYPE_STRING)
        ->and(xlsxReportColumn($items, 'Elemento del inventario'))->toBe([$item->name])
        ->and(xlsxReportSummary($workbook)['Valor del inventario'])->toBe(6.38);
    $this->getJson(xlsxReportUrl($report, ['inventory_item_id' => $foreign->id]))
        ->assertUnprocessable()->assertJsonValidationErrors('inventory_item_id');
    $this->actingAs(Employee::factory()->create()->user, 'sanctum')->getJson(xlsxReportUrl($report))->assertForbidden();
});

test('payroll exports the employee totals and their shift details on separate sheets', function () {
    $employee = Employee::factory()->create(['hourly_rate' => '20.00']);
    $shift = WorkShift::factory()->create(['employee_id' => $employee->user_id,
        'clock_in' => '2026-11-06 12:00:00', 'clock_out' => '2026-11-06 13:30:00']);
    $other = Employee::factory()->create();
    WorkShift::factory()->create(['employee_id' => $other->user_id, 'clock_in' => '2026-11-06 12:00:00']);
    $report = 'payroll';
    $workbook = readReportXlsx($this->getJson(xlsxReportUrl($report, [
        'from' => '2026-11-06', 'to' => '2026-11-06', 'employee_id' => $employee->user_id,
    ])), $report);
    expect(xlsxReportColumn($workbook->getSheetByName('Estimado por empleado'), 'Empleado'))->toBe([$employee->user->name])
        ->and(xlsxReportColumn($workbook->getSheetByName('Marcas de entrada y salida'), 'Empleado'))->toBe([$employee->user->name])
        ->and(xlsxReportSummary($workbook)['Pago estimado'])->toEqual(30);
});

test('audit exports long snapshots without truncating cell text', function () {
    $this->travelTo(now()->setDate(2026, 11, 6)->startOfDay());
    $description = str_repeat('a', 33000).' á🍽';
    $menu = MenuItem::factory()->create(['description' => $description]);
    $report = 'menu-audit';
    $workbook = readReportXlsx($this->getJson(xlsxReportUrl($report, [
        'from' => '2026-11-06', 'to' => '2026-11-06', 'menu_item_id' => $menu->id,
    ])), $report);
    $entries = $workbook->getSheetByName('Cambios registrados');
    [$start] = Coordinate::rangeBoundaries($entries->getAutoFilter()->getRange());
    $headings = $entries->toArray(null, false, false)[$start[1] - 1];
    $parts = [];
    foreach ($headings as $heading) {
        if (str_starts_with($heading, 'Valores nuevos')) {
            $part = xlsxReportColumn($entries, $heading)[0];
            expect(mb_strlen($part))->toBeLessThanOrEqual(16000)
                ->and(xlsxReportCell($entries, $heading)->getDataType())->toBe(DataType::TYPE_STRING);
            $parts[] = $part;
        }
    }
    expect(count($parts))->toBeGreaterThan(1)
        ->and(implode('', $parts))->toContain('Descripción: '.$description);

});

test('the export registry covers exactly the named administrative report routes', function () {
    $routes = collect(Route::getRoutes()->getRoutes())->map->getName()->filter(fn ($name) => str_starts_with($name ?? '', 'admin.reports.'))
        ->map(fn ($name) => substr($name, strlen('admin.reports.')))->sort()->values()->all();
    $registered = array_keys(ReportExportRegistry::all());
    sort($registered);
    expect($registered)->toBe($routes)->toHaveCount(20);
});

test('numeric payment rows and totals match JSON without counting an online card payment twice', function () {
    foreach (['pos', 'customer_app'] as $source) {
        $order = Order::factory()->create(['source' => $source, 'waiter_employee_id' => null, 'cash_register_id' => null,
            'status' => 'closed', 'closed_at' => '2026-11-06 12:30:00']);
        $order->payments()->create(['method' => 'card', 'amount' => '12.05', 'surcharge_amount' => '0.15']);
        if ($source === 'customer_app') {
            $order->advancePayment()->create(['stripe_account_id' => 'acct_Report', 'currency' => 'USD', 'amount' => '12.20',
                'request_key' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64),
                'status' => 'captured', 'captured_at' => '2026-11-06 12:30:00']);
        }
        if ($source === 'pos') {
            $order->payments()->create(['method' => 'cash', 'amount' => '26.75']);
        }
    }
    $filters = ['from' => '2026-11-06', 'to' => '2026-11-06'];
    $json = $this->getJson('/api/v1/admin/reports/payment-transactions?'.http_build_query($filters))->assertOk()->json('data');
    $book = readReportXlsx($this->getJson(xlsxReportUrl('payment-transactions', $filters)), 'payment-transactions');
    $sheet = $book->getSheetByName('Transacciones por tipo de pago');
    foreach (['Monto base (USD)' => 'amount', 'Ajuste por tarjeta (USD)' => 'surcharge_amount', 'Total cobrado (USD)' => 'total_amount', 'Transacciones' => 'transaction_count'] as $heading => $field) {
        expect(xlsxReportColumn($sheet, $heading))->toEqual(array_column(array_values($json['by_type']), $field));
        foreach (range(0, 3) as $index) {
            expect(xlsxReportCell($sheet, $heading, $index)->getDataType())->toBe(DataType::TYPE_NUMERIC);
        }
        $column = xlsxReportCell($sheet, $heading)->getColumn();
        expect($sheet->getCell($column.$sheet->getHighestDataRow())->getValue())->toEqual((float) $json['totals'][$field]);
    }
    expect($json['by_type']['card']['transaction_count'])->toBe(1)
        ->and($json['by_type']['online']['transaction_count'])->toBe(1);
});

test('Excel dates use the restaurant time zone while report date filters keep their JSON semantics', function () {
    $order = Order::factory()->create(['waiter_employee_id' => null, 'cash_register_id' => null,
        'status' => 'closed', 'closed_at' => '2026-11-07 02:30:00']);
    $book = readReportXlsx($this->getJson(xlsxReportUrl('orders', ['from' => '2026-11-07', 'to' => '2026-11-07', 'type' => 'paid'])), 'orders');
    $cell = xlsxReportCell($book->getSheetByName('Órdenes del periodo'), 'Cierre');
    expect($cell->getDataType())->toBe(DataType::TYPE_NUMERIC)
        ->and(Date::isDateTime($cell))->toBeTrue()
        ->and(Date::excelToDateTimeObject($cell->getValue())->format('Y-m-d H:i'))->toBe('2026-11-06 20:30')
        ->and($cell->getStyle()->getNumberFormat()->getFormatCode())->toBe('dd/mm/yyyy hh:mm')
        ->and(xlsxReportSummary($book)['Zona horaria'])->toBe('America/Mexico_City');
});

test('Spanish and English labels and enums follow the signed in user instead of Accept Language', function () {
    $order = Order::factory()->create(['waiter_employee_id' => null, 'cash_register_id' => null, 'status' => 'closed', 'closed_at' => '2026-11-06 12:00:00']);
    $order->payments()->create(['method' => 'cash', 'amount' => '10.00']);
    $filters = ['from' => '2026-11-06', 'to' => '2026-11-06'];
    $es = readReportXlsx($this->withHeader('Accept-Language', 'en')->getJson(xlsxReportUrl('payment-transactions', $filters)), 'payment-transactions');
    expect($es->getSheetNames()[0])->toBe('Resumen')
        ->and(xlsxReportColumn($es->getSheet(1), 'Tipo de pago')[0])->toBe('Efectivo');
    $this->admins[0]->forceFill(['locale' => 'en'])->save();
    $en = readReportXlsx($this->withHeader('Accept-Language', 'es')->getJson(xlsxReportUrl('payment-transactions', $filters)), 'payment-transactions');
    expect($en->getSheetNames()[0])->toBe('Summary')
        ->and($en->getSheet(0)->getCell('A1')->getValue())->toBe('Transactions by payment type')
        ->and(xlsxReportColumn($en->getSheet(1), 'Payment type')[0])->toBe('Cash')
        ->and($en->getSheet(0)->getCell('B4')->getStyle()->getNumberFormat()->getFormatCode())->toBe('mm/dd/yyyy hh:mm');
});

test('percentages and inventory decimals are real numeric values without rounding stored precision', function () {
    $item = MenuItem::factory()->create();
    $item->category->superCategory->taxClass->update(['percentage' => '12.34']);
    $book = readReportXlsx($this->getJson(xlsxReportUrl('tax-associations')), 'tax-associations');
    $rate = xlsxReportCell($book->getSheet(1), 'Porcentaje');
    expect($rate->getDataType())->toBe(DataType::TYPE_NUMERIC)
        ->and($rate->getValue())->toBe(0.1234)
        ->and($rate->getStyle()->getNumberFormat()->getFormatCode())->toBe('0.00%');
    InventoryItem::factory()->create(['current_stock' => '3.125', 'unit_cost' => '2.1250']);
    $stock = readReportXlsx($this->getJson(xlsxReportUrl('inventory-value')), 'inventory-value');
    $cell = xlsxReportCell($stock->getSheet(1), 'Existencia actual');
    expect($cell->getDataType())->toBe(DataType::TYPE_NUMERIC)
        ->and($cell->getValue())->toBe(3.125)
        ->and($cell->getStyle()->getNumberFormat()->getFormatCode())->toBe('#,##0.000')
        ->and(xlsxReportCell($stock->getSheet(1), 'Costo unitario (USD)')->getValue())->toBe(2.125);
});

test('all formula prefixes remain explicit text', function (string $prefix) {
    InventoryItem::factory()->create(['name' => $prefix.'1+1']);
    $book = readReportXlsx($this->getJson(xlsxReportUrl('inventory-value')), 'inventory-value');
    $cell = xlsxReportCell($book->getSheet(1), 'Elemento del inventario');
    expect($cell->getValue())->toBe($prefix.'1+1')
        ->and($cell->getDataType())->toBe(DataType::TYPE_STRING);
})->with(['=', '+', '-', '@']);

test('workbook formatting performs no database queries', function () {
    DB::enableQueryLog();
    DB::flushQueryLog();
    $book = new ReportWorkbook(['orders' => ['order_count' => 2, 'subtotal' => '100.00', 'net_consumption' => '90.00'],
        'external_platform' => [], 'totals' => ['sale_count' => 2, 'total_amount' => '110.00']],
        ReportExportRegistry::get('sales-summary'), ['restaurant' => 'Test restaurant', 'timezone' => 'UTC', 'currency' => 'USD', 'locale' => 'es', 'generated_at' => '2026-11-06T12:00:00Z']);
    Excel::raw($book, Writer::XLSX);
    expect(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();
});

test('sales summary groups indicators and exports unchanged JSON values', function () {
    $this->admins[0]->employee->restaurant->update(['name' => 'Casa Nopal (datos de prueba)']);
    $this->travelTo(CarbonImmutable::parse('2026-11-06T18:00:00Z'));
    $order = Order::factory()->create(['waiter_employee_id' => null, 'cash_register_id' => null,
        'status' => 'closed', 'closed_at' => '2026-11-06 18:00:00', 'subtotal' => '1000.00',
        'discount_total' => '100.00', 'loyalty_redeemed_amount' => '50.00', 'tax_total' => '136.00',
        'delivery_fee' => '20.00', 'tip_amount' => '50.00', 'surcharge_total' => '25.00', 'total' => '1081.00']);
    ExternalPlatformSale::factory()->create(['total_amount' => '300.00', 'commission_amount' => '45.00', 'sale_date' => '2026-11-06 18:00:00']);
    $filters = ['from' => '2026-11-06', 'to' => '2026-11-06'];
    $json = $this->getJson('/api/v1/admin/reports/sales-summary?'.http_build_query($filters))->assertOk()->json('data');
    $response = $this->getJson(xlsxReportUrl('sales-summary', $filters));
    if ($sample = getenv('REPORT_XLSX_SAMPLE_PATH')) {
        copy($response->baseResponse->getFile()->getPathname(), $sample);
    }
    $book = readReportXlsx($response, 'sales-summary');
    if ($sample) {
        IOFactory::createWriter($book, 'Html')->save($sample.'.html');
    }
    $summary = xlsxReportSummary($book);
    expect($summary['Consumo neto'])->toEqual((float) $json['orders']['net_consumption'])
        ->and($summary['Venta total'])->toEqual((float) $json['totals']['total_amount'])
        ->and($summary['Importe después de comisión'])->toEqual((float) $json['totals']['amount_after_platform_commission'])
        ->and($summary['Venta total'])->toEqual(1381)
        ->and($summary['Importe después de comisión'])->toEqual(1336);
});

test('legacy cancellation dates are identified instead of presented as an exact cancellation time', function () {
    Order::factory()->create(['waiter_employee_id' => null, 'cash_register_id' => null, 'status' => 'cancelled',
        'cancelled_at' => null, 'created_at' => '2026-11-06 18:00:00']);
    $filters = ['from' => '2026-11-06', 'to' => '2026-11-06'];
    $this->getJson('/api/v1/admin/reports/cancellations?'.http_build_query($filters))->assertOk()->assertJsonPath('data.orders.0.cancelled_at', null);
    $book = readReportXlsx($this->getJson(xlsxReportUrl('cancellations', $filters)), 'cancellations');
    $sheet = $book->getSheetByName('Órdenes canceladas');
    expect(xlsxReportColumn($sheet, 'Origen de la fecha'))->toBe(['Fecha de creación (registro antiguo)'])
        ->and(Date::excelToDateTimeObject(xlsxReportCell($sheet, 'Fecha y origen')->getValue())->format('Y-m-d H:i'))->toBe('2026-11-06 12:00');
});

test('optional product filters keep the XLSX totals equal to the filtered JSON', function (string $report) {
    $menu = MenuItem::factory()->create(['name' => 'Sopa']);
    $otherMenu = MenuItem::factory()->create(['name' => 'Agua']);
    $ingredient = InventoryItem::factory()->create(['unit_cost' => '2.5000']);
    $menu->ingredients()->create(['inventory_item_id' => $ingredient->id, 'quantity' => '2.000']);
    $waiter = Employee::factory()->create();
    $order = Order::factory()->create(['waiter_employee_id' => $waiter->user_id, 'cash_register_id' => null]);
    OrderItem::factory()->for($order)->for($menu)->create(['quantity' => 2, 'unit_price' => '15.00']);
    OrderItem::factory()->for($order)->for($otherMenu)->create(['quantity' => 1, 'unit_price' => '10.00']);
    $order->update(['status' => 'closed', 'closed_at' => '2026-11-06 12:00:00',
        'subtotal' => '40.00', 'loyalty_redeemed_amount' => '4.00']);
    $filters = ['from' => '2026-11-06', 'to' => '2026-11-06', 'menu_item_id' => $menu->id];
    if ($report === 'employee-product-sales') {
        $filters += ['employee_id' => $waiter->user_id, 'role' => 'waiter'];
    }
    $json = $this->getJson('/api/v1/admin/reports/'.$report.'?'.http_build_query($filters))->assertOk();
    $workbook = readReportXlsx($this->getJson(xlsxReportUrl($report, $filters)), $report);
    $summary = xlsxReportSummary($workbook);
    expect($summary['Ventas netas'])->toBe((float) $json->json('data.totals.net_sales'))->toBe(27.0)
        ->and($summary['Elemento del menú'])->toBe('Sopa');
    if ($report === 'employee-product-sales') {
        expect($summary['Empleado'])->toBe($waiter->user->name)->and($summary['Rol'])->toBe('Mesero');
    }
})->with(['profit-margins', 'employee-product-sales']);

test('optional tip employee and role filters apply to JSON and XLSX together', function () {
    $waiter = Employee::factory()->create();
    $other = Employee::factory()->create();
    foreach ([[$waiter, '6.20'], [$other, '30.00']] as [$employee, $tip]) {
        Order::factory()->create(['waiter_employee_id' => $employee->user_id, 'cash_register_id' => null,
            'status' => 'closed', 'closed_at' => '2026-11-06 12:00:00', 'tip_amount' => $tip]);
    }
    $filters = ['from' => '2026-11-06', 'to' => '2026-11-06', 'employee_id' => $waiter->user_id, 'role' => 'waiter'];
    $json = $this->getJson('/api/v1/admin/reports/tips?'.http_build_query($filters))->assertOk();
    $workbook = readReportXlsx($this->getJson(xlsxReportUrl('tips', $filters)), 'tips');
    $summary = xlsxReportSummary($workbook);
    expect($summary['Propinas'])->toBe((float) $json->json('data.totals.tip_amount'))->toBe(6.2)
        ->and($summary['Órdenes con propina'])->toBe(1)->and($summary['Rol'])->toBe('Mesero');
});
