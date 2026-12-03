<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\InventoryAdjustmentRequest;
use App\Http\Requests\Inventory\InventoryFilterRequest;
use App\Http\Resources\InventoryItemResource;
use App\Models\InventoryAdjustment;
use App\Models\InventoryItem;
use App\Models\InventoryLoss;
use App\Models\InventoryMovement;
use App\Models\Restaurant;
use App\Services\Reports\InventoryValueReport;
use App\Support\RestaurantContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryActivityController extends Controller
{
    public function summary(InventoryValueReport $report): JsonResponse
    {
        $restaurant = Restaurant::findOrFail(app(RestaurantContext::class)->id());
        $totals = $report->summarize(null)['totals'];

        return response()->json(['data' => ['ingredient_count' => $totals['item_count'], 'value' => $totals['value'], 'low_stock_count' => InventoryItem::whereColumn('current_stock', '<=', 'low_stock_threshold')->count(), 'currency' => $restaurant->currency ?? 'USD', 'timezone' => $restaurant->timezone ?? 'UTC']]);
    }

    public function adjust(InventoryAdjustmentRequest $request, InventoryItem $inventoryItem): InventoryItemResource
    {
        return DB::transaction(function () use ($request, $inventoryItem) {
            $item = InventoryItem::whereKey($inventoryItem->id)->lockForUpdate()->firstOrFail();
            $data = $request->validated();
            $delta = BigDecimal::of((string) $data['quantity']);
            if ($data['direction'] === 'out') {
                $delta = $delta->negated();
            }
            $after = BigDecimal::of($item->current_stock)->plus($delta);
            if ($after->isNegative() || $after->isGreaterThan('999999999.999')) {
                throw ValidationException::withMessages(['quantity' => __('El ajuste debe mantener las existencias entre 0 y 999999999.999.')]);
            }
            InventoryAdjustment::create(['inventory_item_id' => $item->id, 'registered_by_employee_id' => $request->user()->employee->user_id, 'quantity' => (string) $delta, 'stock_before' => $item->current_stock, 'stock_after' => (string) $after, 'reason' => trim($data['reason'])]);
            $item->update(['current_stock' => (string) $after]);

            return new InventoryItemResource($item->refresh());
        });
    }

    public function index(InventoryFilterRequest $request): JsonResponse
    {
        $adjustments = InventoryAdjustment::query()->join('inventory_items as stock_items', 'stock_items.id', '=', 'inventory_adjustments.inventory_item_id')->join('users as actors', 'actors.id', '=', 'inventory_adjustments.registered_by_employee_id')
            ->selectRaw("inventory_adjustments.id, inventory_adjustments.inventory_item_id, stock_items.name as ingredient_name, stock_items.unit, stock_items.unit_cost, inventory_adjustments.quantity, 'adjustment' as type, inventory_adjustments.reason, actors.name as employee_name, actors.id as employee_id, inventory_adjustments.created_at, inventory_adjustments.stock_before, inventory_adjustments.stock_after, NULL as order_id");
        $losses = InventoryLoss::query()->join('inventory_items as stock_items', 'stock_items.id', '=', 'inventory_losses.inventory_item_id')->join('users as actors', 'actors.id', '=', 'inventory_losses.registered_by_employee_id')
            ->selectRaw("inventory_losses.id, inventory_losses.inventory_item_id, stock_items.name as ingredient_name, stock_items.unit, stock_items.unit_cost, -inventory_losses.quantity as quantity, 'loss' as type, inventory_losses.reason, actors.name as employee_name, actors.id as employee_id, inventory_losses.created_at, NULL as stock_before, NULL as stock_after, NULL as order_id");
        $consumptions = InventoryMovement::query()->join('inventory_items as stock_items', 'stock_items.id', '=', 'inventory_movements.inventory_item_id')->join('order_items as lines', 'lines.id', '=', 'inventory_movements.order_item_id')->join('orders as sales', 'sales.id', '=', 'lines.order_id')->leftJoin('users as actors', 'actors.id', '=', 'sales.waiter_employee_id')->leftJoin('users as customers', 'customers.id', '=', 'sales.customer_id')
            ->selectRaw("inventory_movements.id, inventory_movements.inventory_item_id, stock_items.name as ingredient_name, stock_items.unit, stock_items.unit_cost, inventory_movements.quantity, 'consumption' as type, NULL as reason, COALESCE(actors.name, customers.name) as employee_name, actors.id as employee_id, inventory_movements.created_at, NULL as stock_before, NULL as stock_after, sales.id as order_id");
        $union = $adjustments->toBase()->unionAll($losses->toBase())->unionAll($consumptions->toBase());
        $query = DB::query()->fromSub($union, 'activity');
        foreach (['inventory_item_id', 'employee_id'] as $key) {
            if ($request->filled($key)) {
                $query->where($key, $request->integer($key));
            }
        }
        if ($request->filled('search')) {
            $query->where('ingredient_name', 'like', '%'.$request->string('search')->trim().'%');
        }
        $timezone = Restaurant::findOrFail(app(RestaurantContext::class)->id())->timezone ?? 'UTC';
        if ($request->filled('from')) {
            $query->where('created_at', '>=', CarbonImmutable::parse($request->input('from'), $timezone)->startOfDay()->utc());
        }
        if ($request->filled('to')) {
            $query->where('created_at', '<', CarbonImmutable::parse($request->input('to'), $timezone)->addDay()->startOfDay()->utc());
        }
        $page = $query->orderByDesc('created_at')->orderBy('type')->orderByDesc('id')->paginate(20);
        $rows = collect($page->items())->map(function ($row) {
            $row->quantity = (string) BigDecimal::of((string) $row->quantity)->toScale(3);
            $row->unit_cost = (string) BigDecimal::of((string) $row->unit_cost)->toScale(4);
            $row->value = (string) BigDecimal::of($row->quantity)->abs()->multipliedBy($row->unit_cost)->toScale(2, RoundingMode::HalfUp);
            $row->created_at = CarbonImmutable::parse($row->created_at, 'UTC')->toISOString();

            return $row;
        });

        return response()->json(['data' => $rows, 'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()], 'valuation_basis' => 'current_unit_cost']);
    }
}
