<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\CashMovementResource;
use App\Http\Resources\CashRegisterResource;
use App\Models\CashRegister;
use App\Models\Order;
use App\Models\Restaurant;
use App\Services\OrderTotals;
use App\Support\RestaurantContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

class CashWorkspaceController extends Controller
{
    public function summary(): JsonResponse
    {
        return DB::transaction(function () {
            $restaurant = Restaurant::findOrFail(app(RestaurantContext::class)->id());
            $register = CashRegister::whereNull('closed_at')->with('openedBy.user:id,name')
                ->withSum('cashPayments as cash_sales', 'amount')
                ->withSum(['movements as cash_in' => fn (Builder $query) => $query->where('type', 'cash_in')], 'amount')
                ->withSum(['movements as cash_out' => fn (Builder $query) => $query->where('type', 'cash_out')], 'amount')
                ->orderByDesc('id')->first();

            return response()->json(['data' => [
                'currency' => $restaurant->currency,
                'timezone' => $restaurant->timezone,
                'register' => $register ? new CashRegisterResource($register) : null,
                'cash_sales' => $this->amount($register?->cash_sales),
                'cash_in' => $this->amount($register?->cash_in),
                'cash_out' => $this->amount($register?->cash_out),
                'expected_cash' => $register ? (string) $register->expectedCash() : '0.00',
                'pending_order_count' => $register ? Order::where('cash_register_id', $register->id)->blockingCashClosure()->count() : 0,
                'recent_movements' => $register ? CashMovementResource::collection($register->movements()
                    ->with('registeredBy.user:id,name')->orderByDesc('created_at')->orderByDesc('id')->limit(5)->get()) : [],
            ]]);
        });
    }

    public function prebills(Request $request, OrderTotals $totals): AnonymousResourceCollection
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $restaurant = Restaurant::findOrFail(app(RestaurantContext::class)->id());
        $orders = Order::where('source', 'pos')->where('status', 'sent')->whereNotNull('sent_at')->whereNull('closed_at')
            ->whereHas('cashRegister', fn (Builder $query) => $query->whereNull('closed_at'))
            ->with(['items' => fn (HasMany $query) => $query->where('cancelled', false)->with('menuItem:id,name')])
            ->orderByDesc('id')->paginate(20)->through(fn (Order $order) => [
                'id' => $order->id,
                'service_type' => $order->service_type,
                'table_number' => $order->table_number,
                'delivery_fee' => $order->delivery_fee,
                'items' => $order->items->map(fn ($item) => [
                    'id' => $item->id, 'description' => $item->menuItem?->name, 'quantity' => $item->quantity, 'unit_price' => $item->unit_price,
                ]),
                ...$totals->calculate($order, $order->items),
            ]);

        return JsonResource::collection($orders)->additional(['currency' => $restaurant->currency, 'restaurant_name' => $restaurant->name]);
    }

    private function amount(mixed $value): string
    {
        return (string) BigDecimal::of((string) ($value ?? '0.00'))->toScale(2, RoundingMode::HalfUp);
    }
}
