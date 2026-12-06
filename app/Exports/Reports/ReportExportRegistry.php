<?php

namespace App\Exports\Reports;

use InvalidArgumentException;

class ReportExportRegistry
{
    public static function get(string $slug): array
    {
        return self::all()[$slug] ?? throw new InvalidArgumentException("Undefined report export: {$slug}");
    }

    public static function all(): array
    {
        return [
            'payment-transactions' => [
                'title' => 'Transacciones por tipo de pago',
                'note' => 'Los pedidos en línea se agrupan aparte de tarjeta y no se cuentan dos veces. El ajuste por tarjeta se muestra separado del monto base. No incluye ventas por plataformas externas.',
                'summary' => [
                    'Totales' => [
                        self::column('totals.total_amount', 'Total cobrado', type: 'money', width: 23),
                        self::column('totals.amount', 'Monto base', type: 'money', width: 23),
                        self::column('totals.surcharge_amount', 'Ajuste por tarjeta', type: 'money', width: 23),
                        self::column('totals.transaction_count', 'Transacciones', type: 'integer', width: 18),
                    ],
                ],
                'tables' => [
                    [
                        'name' => 'Transacciones por tipo de pago',
                        'path' => 'by_type',
                        'mode' => 'payments',
                        'columns' => [
                            self::column('type', 'Tipo de pago', type: 'payment', width: 23),
                            self::column('transaction_count', 'Transacciones', type: 'integer', width: 18, total: 'totals.transaction_count'),
                            self::column('amount', 'Monto base', type: 'money', width: 23, total: 'totals.amount'),
                            self::column('surcharge_amount', 'Ajuste por tarjeta', type: 'money', width: 23, total: 'totals.surcharge_amount'),
                            self::column('total_amount', 'Total cobrado', type: 'money', width: 23, total: 'totals.total_amount'),
                        ],
                    ],
                ],
            ],
            'orders' => [
                'title' => 'Reporte de órdenes',
                'note' => 'Órdenes pagadas por fecha de cierre; abiertas y en línea por fecha de creación. El XLSX incluye todas las órdenes del tipo y rango consultados. La búsqueda se aplica a la página cargada.',
                'summary' => [],
                'tables' => [
                    [
                        'name' => 'Órdenes del periodo',
                        'path' => 'orders',
                        'mode' => 'list',
                        'columns' => [
                            self::column('id', 'Orden', type: 'reference', width: 16),
                            self::column('source', 'Origen', type: 'source', width: 23),
                            self::column('status', 'Estado', type: 'status', width: 23),
                            self::column('service_type', 'Servicio', type: 'service', width: 23),
                            self::column('table_number', 'Mesa', type: 'text', width: 30),
                            self::column('waiter_employee_id', 'Mesero', type: 'reference', width: 16),
                            self::column('cash_register_id', 'Caja', type: 'reference', width: 16),
                            self::column('created_at', 'Creación', type: 'datetime', width: 23),
                            self::column('closed_at', 'Cierre', type: 'datetime', width: 23),
                            self::column('advance_payment_status', 'Pago en línea', type: 'payment_status', width: 23),
                            self::column('total', 'Total', type: 'money', width: 23),
                        ],
                    ],
                ],
            ],
            'tax-associations' => [
                'title' => 'Asociación de impuestos',
                'note' => 'Asociación vigente de elementos activos e inactivos. El porcentaje se obtiene de su categoría y súper categoría; no corresponde a un historial de ventas. El XLSX incluye todos los elementos, no solo esta página.',
                'summary' => [],
                'tables' => [
                    [
                        'name' => 'Impuestos por elemento del menú',
                        'path' => 'items',
                        'mode' => 'list',
                        'columns' => [
                            self::column('menu_item_name', 'Elemento del menú', type: 'text', width: 30),
                            self::column('active', 'Estado', type: 'boolean', width: 23),
                            self::column('category.name', 'Categoría', type: 'text', width: 30),
                            self::column('super_category.name', 'Súper categoría', type: 'text', width: 30),
                            self::column('tax_class.name', 'Clase de impuesto', type: 'text', width: 30),
                            self::column('tax_class.percentage', 'Porcentaje', type: 'percent', width: 20),
                        ],
                    ],
                ],
            ],
            'sales-summary' => [
                'title' => 'Resumen de ventas',
                'note' => 'Órdenes cerradas por fecha de cierre y ventas externas por fecha registrada. Venta total incluye impuestos, envío, propina y ajuste por tarjeta; no equivale a consumo neto. El horario se aplica a cada día del periodo. Filtrar por caja excluye ventas externas y órdenes sin esa caja.',
                'summary' => [
                    'Ventas de órdenes' => [
                        self::column('orders.order_count', 'Órdenes', type: 'integer', width: 18),
                        self::column('orders.subtotal', 'Subtotal', type: 'money', width: 23),
                        self::column('orders.discount_total', 'Descuentos y cortesías', type: 'money', width: 23),
                        self::column('orders.loyalty_redeemed_amount', 'Canje de puntos', type: 'money', width: 23),
                        self::column('orders.net_consumption', 'Consumo neto', type: 'money', width: 23),
                        self::column('orders.tax_total', 'Impuestos', type: 'money', width: 23),
                        self::column('orders.delivery_fee', 'Tarifa de envío', type: 'money', width: 23),
                        self::column('orders.tip_amount', 'Propina', type: 'money', width: 23),
                        self::column('orders.surcharge_total', 'Ajuste por tarjeta', type: 'money', width: 23),
                        self::column('orders.total', 'Total de órdenes', type: 'money', width: 23),
                    ],
                    'Plataformas externas' => [
                        self::column('external_platform.sale_count', 'Ventas', type: 'integer', width: 18),
                        self::column('external_platform.total_amount', 'Venta bruta', type: 'money', width: 23),
                        self::column('external_platform.commission_amount', 'Comisión', type: 'money', width: 23),
                        self::column('external_platform.net_amount', 'Importe después de comisión', type: 'money', width: 23),
                    ],
                    'Totales' => [
                        self::column('totals.total_amount', 'Venta total', type: 'money', width: 23),
                        self::column('totals.amount_after_platform_commission', 'Importe después de comisión', type: 'money', width: 23),
                        self::column('totals.sale_count', 'Ventas', type: 'integer', width: 18),
                    ],
                ],
                'tables' => [],
            ],
            'products' => [
                'title' => 'Reporte de productos',
                'note' => 'Ventas por fecha de cierre y devoluciones por fecha de devolución, aunque la venta sea de otro periodo. El total excluye propina, envío y ajuste por tarjeta. El costo estimado usa la receta y costos actuales; — indica que no hay receta. El impuesto pagado se distribuye usando las tasas actuales como ponderación. No incluye ventas por plataformas externas.',
                'summary' => [
                    'Totales' => [
                        self::column('totals.quantity_sold', 'Cantidad vendida', type: 'integer', width: 18),
                        self::column('totals.quantity_returned', 'Cantidad devuelta', type: 'integer', width: 18),
                        self::column('totals.gross_sales', 'Ventas brutas', type: 'money', width: 23),
                        self::column('totals.discount_total', 'Descuentos y cortesías', type: 'money', width: 23),
                        self::column('totals.loyalty_redeemed_amount', 'Canje de puntos', type: 'money', width: 23),
                        self::column('totals.returns_amount', 'Devoluciones sin impuesto', type: 'money', width: 23),
                        self::column('totals.returns_tax_amount', 'Impuesto devuelto', type: 'money', width: 23),
                        self::column('totals.net_sales', 'Ventas netas', type: 'money', width: 23),
                        self::column('totals.tax_total', 'Impuesto neto', type: 'money', width: 23),
                        self::column('totals.total_sales', 'Total con impuesto', type: 'money', width: 23),
                    ],
                ],
                'tables' => [
                    [
                        'name' => 'Ventas y devoluciones por elemento del menú',
                        'path' => 'products',
                        'mode' => 'list',
                        'columns' => [
                            self::column('menu_item_name', 'Elemento del menú', type: 'text', width: 30),
                            self::column('super_category.name', 'Súper categoría', type: 'text', width: 30),
                            self::column('category.name', 'Categoría', type: 'text', width: 30),
                            self::column('estimated_unit_cost', 'Costo unitario estimado', type: 'money', width: 23),
                            self::column('quantity_sold', 'Cantidad vendida', type: 'integer', width: 18, total: 'totals.quantity_sold'),
                            self::column('quantity_returned', 'Cantidad devuelta', type: 'integer', width: 18, total: 'totals.quantity_returned'),
                            self::column('gross_sales', 'Ventas brutas', type: 'money', width: 23, total: 'totals.gross_sales'),
                            self::column('discount_total', 'Descuentos y cortesías', type: 'money', width: 23, total: 'totals.discount_total'),
                            self::column('loyalty_redeemed_amount', 'Canje de puntos', type: 'money', width: 23, total: 'totals.loyalty_redeemed_amount'),
                            self::column('returns_amount', 'Devoluciones sin impuesto', type: 'money', width: 23, total: 'totals.returns_amount'),
                            self::column('returns_tax_amount', 'Impuesto devuelto', type: 'money', width: 23, total: 'totals.returns_tax_amount'),
                            self::column('net_sales', 'Ventas netas', type: 'money', width: 23, total: 'totals.net_sales'),
                            self::column('tax_total', 'Impuesto neto', type: 'money', width: 23, total: 'totals.tax_total'),
                            self::column('total_sales', 'Total con impuesto', type: 'money', width: 23, total: 'totals.total_sales'),
                        ],
                    ],
                ],
            ],
            'courtesies' => [
                'title' => 'Reporte de cortesías',
                'note' => 'Filtra por fecha de aplicación de la cortesía, no de cierre de la orden. Incluye todos los estados; el monto autorizado no representa ventas cobradas. Varias cortesías de la misma orden se cuentan como una orden.',
                'summary' => [
                    'Totales' => [
                        self::column('totals.entry_count', 'Cortesías', type: 'integer', width: 18),
                        self::column('totals.order_count', 'Órdenes distintas', type: 'integer', width: 18),
                        self::column('totals.authorized_amount', 'Monto autorizado', type: 'money', width: 23),
                    ],
                ],
                'tables' => [
                    [
                        'name' => 'Cortesías aplicadas',
                        'path' => 'entries',
                        'mode' => 'list',
                        'columns' => [
                            self::column('created_at', 'Fecha de aplicación', type: 'datetime', width: 23),
                            self::column('order_id', 'Orden', type: 'reference', width: 16),
                            self::column('order.status', 'Estado de la orden', type: 'status', width: 23),
                            self::column('order_item_id', 'Aplicación', type: 'scope', width: 23),
                            self::column('percentage', 'Porcentaje', type: 'percent', width: 20),
                            self::column('amount', 'Monto autorizado', type: 'money', width: 23),
                            self::column('requested_by_employee_id', 'Empleado solicitante', type: 'reference', width: 16),
                            self::column('authorized_by_employee_id', 'Administrador autorizante', type: 'reference', width: 16),
                            self::column('work_shift_id', 'Turno', type: 'reference', width: 16),
                        ],
                        'count' => 'totals.entry_count',
                    ],
                ],
            ],
            'discounts' => [
                'title' => 'Reporte de descuentos',
                'note' => 'Descuentos autorizados por fecha de aplicación, incluidos los de órdenes canceladas. No incluye cortesías ni canjes de puntos; el monto autorizado no representa ventas cobradas.',
                'summary' => [
                    'Totales' => [
                        self::column('totals.entry_count', 'Descuentos', type: 'integer', width: 18),
                        self::column('totals.order_count', 'Órdenes distintas', type: 'integer', width: 18),
                        self::column('totals.authorized_amount', 'Monto autorizado', type: 'money', width: 23),
                    ],
                ],
                'tables' => [
                    [
                        'name' => 'Descuentos aplicados',
                        'path' => 'entries',
                        'mode' => 'list',
                        'columns' => [
                            self::column('created_at', 'Fecha de aplicación', type: 'datetime', width: 23),
                            self::column('order_id', 'Orden', type: 'reference', width: 16),
                            self::column('order.status', 'Estado de la orden', type: 'status', width: 23),
                            self::column('order_item_id', 'Aplicación', type: 'scope', width: 23),
                            self::column('percentage', 'Porcentaje', type: 'percent', width: 20),
                            self::column('amount', 'Monto autorizado', type: 'money', width: 23),
                            self::column('requested_by_employee_id', 'Empleado solicitante', type: 'reference', width: 16),
                            self::column('authorized_by_employee_id', 'Administrador autorizante', type: 'reference', width: 16),
                            self::column('work_shift_id', 'Turno', type: 'reference', width: 16),
                        ],
                        'count' => 'totals.entry_count',
                    ],
                ],
            ],
            'profit-margins' => [
                'title' => 'Margen de ganancia por producto',
                'note' => 'Ventas cerradas del periodo. Estimación con la receta y costos actuales; — significa costo o margen desconocido, no cero. El margen total usa solo productos con costo conocido. No descuenta devoluciones.',
                'summary' => [
                    'Totales' => [
                        self::column('totals.net_sales', 'Ventas netas', type: 'money', width: 23),
                        self::column('totals.costed_net_sales', 'Ventas con costo conocido', type: 'money', width: 23),
                        self::column('totals.uncosted_net_sales', 'Ventas sin costo conocido', type: 'money', width: 23),
                        self::column('totals.estimated_cost', 'Costo estimado', type: 'money', width: 23),
                        self::column('totals.estimated_profit', 'Ganancia estimada', type: 'money', width: 23),
                        self::column('totals.margin_percentage', 'Margen estimado', type: 'percent', width: 20),
                    ],
                ],
                'tables' => [
                    [
                        'name' => 'Margen por elemento del menú',
                        'path' => 'products',
                        'mode' => 'list',
                        'columns' => [
                            self::column('menu_item_name', 'Elemento del menú', type: 'text', width: 30),
                            self::column('quantity_sold', 'Cantidad vendida', type: 'integer', width: 18),
                            self::column('net_sales', 'Ventas netas', type: 'money', width: 23, total: 'totals.net_sales'),
                            self::column('estimated_cost', 'Costo estimado', type: 'money', width: 23, total: 'totals.estimated_cost'),
                            self::column('estimated_profit', 'Ganancia estimada', type: 'money', width: 23, total: 'totals.estimated_profit'),
                            self::column('margin_percentage', 'Margen', type: 'percent', width: 20, total: 'totals.margin_percentage'),
                        ],
                    ],
                ],
            ],
            'taxes-and-exemptions' => [
                'title' => 'Impuestos y exenciones fiscales',
                'note' => 'Los impuestos corresponden a órdenes cerradas por fecha de cierre. Las exenciones se consultan por fecha de aplicación, incluso si la orden sigue abierta o fue cancelada; son registros, no montos de impuesto exento.',
                'summary' => [
                    'Totales' => [
                        self::column('totals.tax_total', 'Impuesto pagado', type: 'money', width: 23),
                        self::column('totals.exemption_count', 'Exenciones', type: 'integer', width: 18),
                    ],
                ],
                'tables' => [
                    [
                        'name' => 'Impuestos de órdenes cerradas',
                        'path' => 'orders',
                        'mode' => 'list',
                        'columns' => [
                            self::column('id', 'Orden', type: 'reference', width: 16),
                            self::column('closed_at', 'Cierre', type: 'datetime', width: 23),
                            self::column('tax_total', 'Impuesto pagado', type: 'money', width: 23, total: 'totals.tax_total'),
                        ],
                    ],
                    [
                        'name' => 'Exenciones aplicadas',
                        'path' => 'exemptions',
                        'mode' => 'list',
                        'columns' => [
                            self::column('created_at', 'Fecha de aplicación', type: 'datetime', width: 23),
                            self::column('order_id', 'Orden', type: 'reference', width: 16),
                            self::column('order.status', 'Estado de la orden', type: 'status', width: 23),
                            self::column('order_item_id', 'Aplicación', type: 'scope', width: 23),
                            self::column('reason', 'Motivo', type: 'text', width: 30),
                            self::column('requested_by_employee_id', 'Empleado solicitante', type: 'reference', width: 16),
                        ],
                        'count' => 'totals.exemption_count',
                    ],
                ],
            ],
            'tips' => [
                'title' => 'Reporte de propinas',
                'note' => 'Propinas de órdenes cerradas en el periodo, por fecha de cierre. Solo incluye órdenes con propina mayor que cero.',
                'summary' => [
                    'Totales' => [
                        self::column('totals.order_count', 'Órdenes con propina', type: 'integer', width: 18),
                        self::column('totals.tip_amount', 'Propinas', type: 'money', width: 23),
                    ],
                ],
                'tables' => [
                    [
                        'name' => 'Propinas por orden',
                        'path' => 'orders',
                        'mode' => 'list',
                        'columns' => [
                            self::column('id', 'Orden', type: 'reference', width: 16),
                            self::column('closed_at', 'Cierre', type: 'datetime', width: 23),
                            self::column('waiter_employee_id', 'Empleado', type: 'reference', width: 16),
                            self::column('tip_amount', 'Propina', type: 'money', width: 23, total: 'totals.tip_amount'),
                        ],
                        'count' => 'totals.order_count',
                    ],
                ],
            ],
            'cancellations' => [
                'title' => 'Reporte de cancelaciones',
                'note' => 'Órdenes y partidas canceladas por fecha de cancelación. En registros antiguos sin esa fecha, el backend usa la fecha de creación (indicada en cada fila). El monto bruto de partidas no es un reembolso ni incluye el total de órdenes canceladas.',
                'summary' => [
                    'Totales' => [
                        self::column('totals.order_count', 'Órdenes canceladas', type: 'integer', width: 18),
                        self::column('totals.item_count', 'Partidas canceladas', type: 'integer', width: 18),
                        self::column('totals.item_quantity', 'Unidades canceladas', type: 'integer', width: 18),
                        self::column('totals.gross_item_amount', 'Monto bruto de partidas', type: 'money', width: 23),
                    ],
                ],
                'tables' => [
                    [
                        'name' => 'Órdenes canceladas',
                        'path' => 'orders',
                        'mode' => 'cancellations',
                        'columns' => [
                            self::column('id', 'Orden', type: 'reference', width: 16),
                            self::column('reported_at', 'Fecha y origen', type: 'datetime', width: 23),
                            self::column('source', 'Origen', type: 'source', width: 23),
                            self::column('waiter_employee_id', 'Empleado', type: 'reference', width: 16),
                            self::column('cancel_reason', 'Motivo', type: 'text', width: 30),
                            self::column('cancel_authorized_by_employee_id', 'Administrador autorizante', type: 'reference', width: 16),
                            self::column('date_basis', 'Origen de la fecha', type: 'text', width: 30),
                        ],
                        'count' => 'totals.order_count',
                    ],
                    [
                        'name' => 'Partidas canceladas',
                        'path' => 'items',
                        'mode' => 'cancellations',
                        'columns' => [
                            self::column('order_id', 'Orden', type: 'reference', width: 16),
                            self::column('menu_item_id', 'Elemento del menú', type: 'reference', width: 16),
                            self::column('quantity', 'Cantidad', type: 'integer', width: 20),
                            self::column('unit_price', 'Precio unitario', type: 'money', width: 23),
                            self::column('reported_at', 'Fecha y origen', type: 'datetime', width: 23),
                            self::column('cancel_reason', 'Motivo', type: 'text', width: 30),
                            self::column('cancelled_by_employee_id', 'Empleado', type: 'reference', width: 16),
                            self::column('cancel_authorized_by_employee_id', 'Administrador autorizante', type: 'reference', width: 16),
                            self::column('date_basis', 'Origen de la fecha', type: 'text', width: 30),
                        ],
                        'count' => 'totals.item_count',
                    ],
                ],
            ],
            'external-platform-sales' => [
                'title' => 'Ventas por plataforma externa',
                'note' => 'Ventas agrupadas por plataforma y fecha de venta registrada. El importe neto descuenta la comisión de la plataforma; no es utilidad después de costos. No incluye los pedidos de la app del Cliente.',
                'summary' => [
                    'Totales' => [
                        self::column('totals.sale_count', 'Ventas', type: 'integer', width: 18),
                        self::column('totals.total_amount', 'Venta bruta', type: 'money', width: 23),
                        self::column('totals.commission_amount', 'Comisión', type: 'money', width: 23),
                        self::column('totals.net_amount', 'Importe neto', type: 'money', width: 23),
                    ],
                ],
                'tables' => [
                    [
                        'name' => 'Ventas por plataforma',
                        'path' => 'platforms',
                        'mode' => 'list',
                        'columns' => [
                            self::column('platform', 'Plataforma', type: 'platform', width: 23),
                            self::column('sale_count', 'Ventas', type: 'integer', width: 18, total: 'totals.sale_count'),
                            self::column('total_amount', 'Venta bruta', type: 'money', width: 23, total: 'totals.total_amount'),
                            self::column('commission_amount', 'Comisión', type: 'money', width: 23, total: 'totals.commission_amount'),
                            self::column('net_amount', 'Importe neto', type: 'money', width: 23, total: 'totals.net_amount'),
                        ],
                    ],
                ],
            ],
            'employee-product-sales' => [
                'title' => 'Ventas de elementos por empleado',
                'note' => 'Órdenes cerradas con empleado asociado, por fecha de cierre y rol actual del empleado. Excluye partidas canceladas y pedidos sin empleado. La venta neta descuenta descuentos, cortesías y canje; no incluye impuesto, propina, envío ni ajuste por tarjeta. No descuenta devoluciones.',
                'summary' => [
                    'Totales' => [
                        self::column('totals.quantity_sold', 'Cantidad vendida', type: 'integer', width: 18),
                        self::column('totals.gross_sales', 'Ventas brutas', type: 'money', width: 23),
                        self::column('totals.net_sales', 'Ventas netas', type: 'money', width: 23),
                    ],
                ],
                'tables' => [
                    [
                        'name' => 'Ventas por empleado y elemento',
                        'path' => 'products',
                        'mode' => 'list',
                        'columns' => [
                            self::column('employee_name', 'Empleado', type: 'text', width: 30),
                            self::column('menu_item_name', 'Elemento del menú', type: 'text', width: 30),
                            self::column('quantity_sold', 'Cantidad vendida', type: 'integer', width: 18, total: 'totals.quantity_sold'),
                            self::column('gross_sales', 'Ventas brutas', type: 'money', width: 23, total: 'totals.gross_sales'),
                            self::column('net_sales', 'Ventas netas', type: 'money', width: 23, total: 'totals.net_sales'),
                        ],
                    ],
                ],
            ],
            'work-shifts' => [
                'title' => 'Resumen de turnos de empleados',
                'note' => 'Turnos que se superponen con el periodo. El tiempo trabajado se recorta al rango consultado. Los turnos abiertos se muestran sin duración; no se estiman horas en curso.',
                'summary' => [
                    'Totales' => [
                        self::column('totals.shift_count', 'Turnos', type: 'integer', width: 18),
                        self::column('totals.open_shift_count', 'Turnos abiertos', type: 'integer', width: 18),
                        self::column('totals.worked_seconds', 'Tiempo trabajado', type: 'text', width: 30),
                    ],
                ],
                'tables' => [
                    [
                        'name' => 'Marcas de turno',
                        'path' => 'shifts',
                        'mode' => 'list',
                        'columns' => [
                            self::column('id', 'Turno', type: 'reference', width: 16),
                            self::column('employee_name', 'Empleado', type: 'text', width: 30),
                            self::column('role', 'Rol actual', type: 'role', width: 23),
                            self::column('hourly_rate', 'Tarifa por hora actual', type: 'money', width: 23),
                            self::column('clock_in', 'Entrada', type: 'datetime', width: 23),
                            self::column('clock_out', 'Salida', type: 'datetime', width: 23),
                            self::column('worked_seconds', 'Tiempo en el periodo', type: 'seconds', width: 23, total: 'totals.worked_seconds'),
                        ],
                        'count' => 'totals.shift_count',
                    ],
                ],
            ],
            'payroll' => [
                'title' => 'Reporte de nómina',
                'note' => 'Estimado con la tarifa actual y la política de horas extra del restaurante. Semanas de lunes a domingo en la zona horaria mostrada; considera horas previas de la misma semana para el umbral. Excluye turnos abiertos del pago. No representa una nómina pagada.',
                'summary' => [
                    'Totales' => [
                        self::column('totals.shift_count', 'Turnos', type: 'integer', width: 18),
                        self::column('totals.open_shift_count', 'Turnos abiertos', type: 'integer', width: 18),
                        self::column('totals.worked_hours', 'Horas trabajadas', type: 'decimal', width: 20),
                        self::column('totals.regular_hours', 'Horas ordinarias', type: 'decimal', width: 20),
                        self::column('totals.overtime_hours', 'Horas extra', type: 'decimal', width: 20),
                        self::column('totals.estimated_pay', 'Pago estimado', type: 'money', width: 23),
                    ],
                    'Política de horas extra' => [
                        self::column('overtime_weekly_hours', 'Horas ordinarias por semana', type: 'decimal', width: 24),
                        self::column('overtime_multiplier', 'Multiplicador de horas extra', type: 'decimal', width: 24),
                    ],
                ],
                'tables' => [
                    [
                        'name' => 'Estimado por empleado',
                        'path' => 'employees',
                        'mode' => 'list',
                        'columns' => [
                            self::column('employee_name', 'Empleado', type: 'text', width: 30),
                            self::column('role', 'Rol actual', type: 'role', width: 23),
                            self::column('hourly_rate', 'Tarifa por hora', type: 'money', width: 23),
                            self::column('worked_hours', 'Horas trabajadas', type: 'decimal', width: 20, total: 'totals.worked_hours'),
                            self::column('regular_hours', 'Horas ordinarias', type: 'decimal', width: 20, total: 'totals.regular_hours'),
                            self::column('overtime_hours', 'Horas extra', type: 'decimal', width: 20, total: 'totals.overtime_hours'),
                            self::column('estimated_pay', 'Pago estimado', type: 'money', width: 23, total: 'totals.estimated_pay'),
                        ],
                    ],
                    [
                        'name' => 'Marcas de entrada y salida',
                        'path' => 'employees',
                        'mode' => 'shifts',
                        'columns' => [
                            self::column('employee_name', 'Empleado', type: 'text', width: 30),
                            self::column('clock_in', 'Entrada', type: 'datetime', width: 23),
                            self::column('clock_out', 'Salida', type: 'datetime', width: 23),
                            self::column('worked_seconds', 'Tiempo en el periodo', type: 'seconds', width: 23, total: 'totals.worked_seconds'),
                        ],
                    ],
                ],
            ],
            'sales-vs-labor' => [
                'title' => 'Ventas vs costo laboral',
                'note' => 'Consumo neto de órdenes cerradas más ventas externas netas de comisión. Costo laboral estimado con tarifa actual y horas extra. Usa la zona horaria del restaurante. Con filtros de empleado/rol, las órdenes se atribuyen al mesero y las ventas externas a quien las registró. — indica porcentaje indefinido si las ventas son cero.',
                'summary' => [
                    'Totales' => [
                        self::column('totals.net_consumption', 'Consumo neto', type: 'money', width: 23),
                        self::column('totals.external_platform_net_sales', 'Ventas externas netas', type: 'money', width: 23),
                        self::column('totals.net_sales', 'Ventas netas', type: 'money', width: 23),
                        self::column('totals.estimated_labor_cost', 'Costo laboral estimado', type: 'money', width: 23),
                        self::column('totals.labor_cost_percentage', 'Costo laboral / ventas', type: 'percent', width: 20),
                    ],
                ],
                'tables' => [],
            ],
            'cash-closures' => [
                'title' => 'Resumen de cierre de caja',
                'note' => 'Cajas cerradas por fecha de cierre. Ventas en efectivo son los pagos registrados en efectivo e incluyen las propinas pagadas en efectivo. Propinas muestra las de órdenes cerradas por todos los métodos y no se suma otra vez al efectivo esperado. Diferencia positiva indica sobrante y negativa, faltante.',
                'summary' => [
                    'Totales' => [
                        self::column('totals.closure_count', 'Cierres', type: 'integer', width: 18),
                        self::column('totals.opening_amount', 'Monto inicial', type: 'money', width: 23),
                        self::column('totals.cash_sales', 'Ventas en efectivo', type: 'money', width: 23),
                        self::column('totals.cash_in', 'Entradas', type: 'money', width: 23),
                        self::column('totals.cash_out', 'Salidas', type: 'money', width: 23),
                        self::column('totals.tip_amount', 'Propinas', type: 'money', width: 23),
                        self::column('totals.expected_cash', 'Efectivo esperado', type: 'money', width: 23),
                        self::column('totals.counted_cash', 'Efectivo contado', type: 'money', width: 23),
                        self::column('totals.difference', 'Diferencia', type: 'money', width: 23),
                    ],
                ],
                'tables' => [
                    [
                        'name' => 'Cierres de caja',
                        'path' => 'closures',
                        'mode' => 'list',
                        'columns' => [
                            self::column('id', 'Caja / turno', type: 'reference', width: 16),
                            self::column('opened_at', 'Apertura', type: 'datetime', width: 23),
                            self::column('closed_at', 'Cierre', type: 'datetime', width: 23),
                            self::column('opened_by_employee_id', 'Abrió', type: 'reference', width: 16),
                            self::column('closed_by_employee_id', 'Cerró', type: 'reference', width: 16),
                            self::column('opening_amount', 'Monto inicial', type: 'money', width: 23, total: 'totals.opening_amount'),
                            self::column('cash_sales', 'Ventas en efectivo', type: 'money', width: 23, total: 'totals.cash_sales'),
                            self::column('cash_in', 'Entradas', type: 'money', width: 23, total: 'totals.cash_in'),
                            self::column('cash_out', 'Salidas', type: 'money', width: 23, total: 'totals.cash_out'),
                            self::column('tip_amount', 'Propinas', type: 'money', width: 23, total: 'totals.tip_amount'),
                            self::column('expected_cash', 'Efectivo esperado', type: 'money', width: 23, total: 'totals.expected_cash'),
                            self::column('counted_cash', 'Efectivo contado', type: 'money', width: 23, total: 'totals.counted_cash'),
                            self::column('difference', 'Diferencia', type: 'money', width: 23, total: 'totals.difference'),
                        ],
                        'count' => 'totals.closure_count',
                    ],
                ],
            ],
            'menu-audit' => [
                'title' => 'Auditoría de elementos del menú',
                'note' => 'Historial por fecha del cambio. Conserva los valores anteriores y nuevos tal como se registraron, incluso para elementos eliminados. Identifica al empleado que hizo el cambio; no muestra PIN. Los identificadores permiten filtrar registros históricos aunque ya no estén en las sugerencias.',
                'summary' => [
                    'Totales' => [
                        self::column('totals.entry_count', 'Cambios registrados', type: 'integer', width: 18),
                    ],
                ],
                'tables' => [
                    [
                        'name' => 'Cambios registrados',
                        'path' => 'entries',
                        'mode' => 'list',
                        'columns' => [
                            self::column('created_at', 'Fecha y hora', type: 'datetime', width: 23),
                            self::column('employee_name', 'Empleado', type: 'text', width: 30),
                            self::column('username', 'Usuario', type: 'text', width: 30),
                            self::column('menu_item_name', 'Elemento del menú', type: 'text', width: 30),
                            self::column('action', 'Acción', type: 'action', width: 23),
                            self::column('old_value', 'Valores anteriores', type: 'snapshot', width: 55),
                            self::column('new_value', 'Valores nuevos', type: 'snapshot', width: 55),
                        ],
                        'count' => 'totals.entry_count',
                    ],
                    [
                        'name' => 'Conteo por acción',
                        'path' => 'totals.by_action',
                        'mode' => 'actions',
                        'columns' => [
                            self::column('action', 'Acción', type: 'action', width: 23),
                            self::column('count', 'Registros', type: 'integer', width: 18),
                        ],
                    ],
                ],
            ],
            'inventory-value' => [
                'title' => 'Valor de inventario',
                'note' => 'Valor actual de existencias por costo unitario registrado; no es una valoración histórica y no admite filtros por fecha. Se conserva la precisión del costo unitario y cada valor monetario viene del backend.',
                'summary' => [
                    'Totales' => [
                        self::column('totals.item_count', 'Elementos', type: 'integer', width: 18),
                        self::column('totals.value', 'Valor del inventario', type: 'money', width: 23),
                    ],
                ],
                'tables' => [
                    [
                        'name' => 'Existencias y valoración actual',
                        'path' => 'items',
                        'mode' => 'list',
                        'columns' => [
                            self::column('name', 'Elemento del inventario', type: 'text', width: 30),
                            self::column('unit', 'Unidad', type: 'unit', width: 23),
                            self::column('current_stock', 'Existencia actual', type: 'inventory', width: 20),
                            self::column('unit_cost', 'Costo unitario', type: 'money', width: 23),
                            self::column('value', 'Valor', type: 'money', width: 23, total: 'totals.value'),
                        ],
                        'count' => 'totals.item_count',
                    ],
                ],
            ],
            'inventory-losses' => [
                'title' => 'Reporte de pérdidas',
                'note' => 'Pérdidas por fecha de registro. Las cantidades se agrupan por elemento y unidad; no se suman unidades distintas ni se inventa un costo de pérdida que la API no devuelve.',
                'summary' => [
                    'Totales' => [
                        self::column('totals.loss_count', 'Pérdidas registradas', type: 'integer', width: 18),
                    ],
                ],
                'tables' => [
                    [
                        'name' => 'Pérdidas registradas',
                        'path' => 'losses',
                        'mode' => 'list',
                        'columns' => [
                            self::column('created_at', 'Fecha y hora', type: 'datetime', width: 23),
                            self::column('inventory_item_id', 'Elemento ID', type: 'reference', width: 16),
                            self::column('name', 'Elemento del inventario', type: 'text', width: 30),
                            self::column('unit', 'Unidad', type: 'unit', width: 23),
                            self::column('quantity', 'Cantidad', type: 'inventory', width: 20),
                            self::column('reason', 'Motivo', type: 'text', width: 30),
                            self::column('registered_by_employee_id', 'Registró', type: 'reference', width: 16),
                        ],
                        'count' => 'totals.loss_count',
                    ],
                    [
                        'name' => 'Totales por elemento y unidad',
                        'path' => 'totals.by_item',
                        'mode' => 'list',
                        'columns' => [
                            self::column('inventory_item_id', 'Elemento ID', type: 'reference', width: 16),
                            self::column('name', 'Elemento del inventario', type: 'text', width: 30),
                            self::column('unit', 'Unidad', type: 'unit', width: 23),
                            self::column('loss_count', 'Registros', type: 'integer', width: 18, total: 'totals.loss_count'),
                            self::column('quantity', 'Cantidad perdida', type: 'inventory', width: 20),
                        ],
                    ],
                ],
            ],
        ];
    }

    /** @return array{path: string, label: string, type: string, width: int, total: ?string} */
    private static function column(string $path, string $label, string $type, int $width, ?string $total = null): array
    {
        return compact('path', 'label', 'type', 'width', 'total');
    }
}
