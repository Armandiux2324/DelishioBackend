<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\StoreAdvanceOrderRequest;
use App\Http\Resources\CustomerMenuItemResource;
use App\Http\Resources\CustomerOrderResource;
use App\Http\Resources\CustomerRestaurantResource;
use App\Http\Resources\PromotionResource;
use App\Models\Category;
use App\Models\LoyaltyBalance;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Promotion;
use App\Models\Restaurant;
use App\Services\CustomerOrderService;
use App\Support\RestaurantContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerApiController extends Controller
{
    public function restaurants(Request $request): JsonResponse
    {
        $this->pagination($request);

        $filters = $request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:100'], 'membership' => ['sometimes', 'in:all,affiliated'], 'benefit' => ['sometimes', 'in:all,loyalty,promotions']]);
        $affiliations = LoyaltyBalance::withoutGlobalScope('restaurant')->where('customer_id', $request->user()->id);
        $restaurants = Restaurant::where('status', 'active')->select('restaurants.*')
            ->selectSub((clone $affiliations)->whereColumn('restaurant_id', 'restaurants.id')->selectRaw('1')->limit(1), 'is_affiliated')
            ->when(($filters['membership'] ?? '') === 'affiliated', fn ($query) => $query->whereIn('id', (clone $affiliations)->select('restaurant_id')))
            ->when($filters['q'] ?? null, fn ($query, $term) => $query->where('name', 'like', '%'.$term.'%'))
            ->when(($filters['benefit'] ?? '') === 'loyalty', fn ($query) => $query->where('loyalty_enabled', true))
            ->when(($filters['benefit'] ?? '') === 'promotions', fn ($query) => $query->whereIn('id', Promotion::withoutGlobalScope('restaurant')->currentlyAvailable()->select('restaurant_id')));

        return CustomerRestaurantResource::collection($restaurants->orderBy('name')->orderBy('id')->paginate(20))->response()->header('Cache-Control', 'no-store, private');
    }

    public function restaurant(Restaurant $restaurant): JsonResponse
    {
        return $this->catalog($restaurant, fn () => (new CustomerRestaurantResource($restaurant))->response());
    }

    public function menu(Request $request, Restaurant $restaurant): JsonResponse
    {
        $this->pagination($request);

        return $this->catalog($restaurant, function () use ($request) {
            $filters = $request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:100'], 'category_id' => ['sometimes', 'integer', 'min:1']]);
            $menu = MenuItem::with('category.superCategory.taxClass')->where('active', true)
                ->whereHas('category', fn ($query) => $query->withoutTrashed()->whereHas('superCategory.taxClass'));
            $categories = Category::whereIn('id', (clone $menu)->select('category_id'))->orderBy('name')->get(['id', 'name']);
            $menu->when($filters['q'] ?? null, fn ($query, $term) => $query->where('name', 'like', '%'.$term.'%'))
                ->when($filters['category_id'] ?? null, fn ($query, $id) => $query->where('category_id', $id));

            return CustomerMenuItemResource::collection($menu->orderBy('name')->orderBy('id')->paginate(20))->additional(['categories' => $categories])->response();
        });
    }

    public function promotions(Request $request, Restaurant $restaurant): JsonResponse
    {
        $this->pagination($request);

        return $this->catalog($restaurant, fn () => PromotionResource::collection(Promotion::currentlyAvailable()
            ->with(['menuItems' => fn ($query) => $query->where('active', true)->whereHas('category', fn ($category) => $category->withoutTrashed()->whereHas('superCategory.taxClass')),
                'categories'])->orderBy('id')->paginate(20))->response());
    }

    public function store(StoreAdvanceOrderRequest $request, Restaurant $restaurant, CustomerOrderService $service): JsonResponse
    {
        try {
            return $this->catalog($restaurant, fn () => (new CustomerOrderResource($service->create($restaurant, $request->validated())))->response()->setStatusCode(201));
        } catch (UniqueConstraintViolationException $exception) {
            abort(409, __('La clave de idempotencia ya se usó con otra solicitud.'));
        }
    }

    public function orders(Request $request): JsonResponse
    {
        $this->pagination($request);
        // Customer history explicitly selects its owner instead of inheriting an employee tenant.
        $filters = $request->validate(['restaurant_id' => ['sometimes', 'integer', 'min:1'], 'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
            'status' => ['sometimes', 'in:open,sent,closed,cancelled'], 'service_type' => ['sometimes', 'in:dine_in,takeout,delivery']]);
        $orders = Order::withoutGlobalScope('restaurant')->where('customer_id', $request->user()->id)
            ->when(isset($filters['restaurant_id']), fn ($query) => $query->where('restaurant_id', $filters['restaurant_id']))
            ->when(isset($filters['from']), fn ($query) => $query->whereDate('created_at', '>=', $filters['from']))
            ->when(isset($filters['to']), fn ($query) => $query->whereDate('created_at', '<=', $filters['to']))
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['service_type']), fn ($query) => $query->where('service_type', $filters['service_type']))
            ->with($this->historyRelations())->orderByDesc('id')->paginate(20);

        $restaurants = Restaurant::withTrashed()->whereIn('id', Order::withoutGlobalScope('restaurant')->where('customer_id', $request->user()->id)->select('restaurant_id'))->orderBy('name')->get(['id', 'name']);

        return CustomerOrderResource::collection($orders)->additional(['restaurants' => $restaurants])->response()->header('Cache-Control', 'no-store, private');
    }

    public function show(Request $request, string $order): JsonResponse
    {
        $order = $this->owned($request, $order);
        $order->load($this->historyRelations());

        return (new CustomerOrderResource($order))->response()->header('Cache-Control', 'no-store, private');
    }

    public function payment(Request $request, string $order, CustomerOrderService $service): JsonResponse
    {
        $request->validate(array_fill_keys(['amount', 'total', 'currency', 'stripe_account_id', 'customer_id', 'restaurant_id',
            'payment_reference', 'payment_confirmed', 'status', 'card_number', 'cvv', 'card', 'payment_method',
            'payment_intent_id', 'refund_attempts', 'authorized_at', 'captured_at', 'surcharge_total', 'loyalty_redeemed_amount'], ['missing']));
        $order = $this->owned($request, $order);
        abort_unless($order->source === 'customer_app', 404);
        $restaurant = Restaurant::findOrFail($order->restaurant_id);

        return $this->catalog($restaurant, fn () => response()->json(['data' => $service->payment($order)]))->header('Cache-Control', 'no-store, private');
    }

    public function points(Request $request): JsonResponse
    {
        $this->pagination($request);
        $balances = LoyaltyBalance::withoutGlobalScope('restaurant')->where('customer_id', $request->user()->id)->with('restaurant')
            ->orderBy('restaurant_id')->paginate(20)->through(fn ($balance) => ['restaurant_id' => $balance->restaurant_id,
                'restaurant_name' => $balance->restaurant?->name, 'points_balance' => $balance->points_balance,
                'currency' => $balance->restaurant?->currency, 'loyalty_enabled' => $balance->restaurant?->loyalty_enabled ?? false,
                'restaurant_available' => $balance->restaurant !== null && ! $balance->restaurant->trashed() && $balance->restaurant->status === 'active',
                'redeem_value' => $balance->restaurant?->loyalty_redeem_value,
                'redeemable_amount' => $balance->restaurant?->loyalty_enabled && $balance->restaurant->loyalty_redeem_value !== null
                    ? (string) BigDecimal::of($balance->points_balance)->multipliedBy($balance->restaurant->loyalty_redeem_value)->toScale(2, RoundingMode::Down) : null]);

        return response()->json($balances)->header('Cache-Control', 'no-store, private');
    }

    private function owned(Request $request, string $id): Order
    {
        return Order::withoutGlobalScope('restaurant')->where('customer_id', $request->user()->id)->whereKey($id)->firstOrFail();
    }

    private function historyRelations(): array
    {
        // Only eager-load children of the already owner-filtered orders, including suspended/deleted restaurant history.
        return ['restaurant' => fn ($query) => $query->withTrashed()->select('id', 'name', 'currency'), 'items' => fn ($query) => $query->withoutGlobalScope('restaurant')->orderBy('id')
            ->with(['menuItem' => fn ($menu) => $menu->withoutGlobalScope('restaurant')->select('id', 'name')]),
            'advancePayment' => fn ($query) => $query->withoutGlobalScope('restaurant')];
    }

    private function catalog(Restaurant $restaurant, Closure $callback): JsonResponse
    {
        abort_unless($restaurant->status === 'active', 404);

        return app(RestaurantContext::class)->run($restaurant, $callback);
    }

    private function pagination(Request $request): void
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
    }
}
