<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Restaurant;
use App\Services\RestaurantStripeConnection;
use App\Support\RestaurantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StripeConnectionController extends Controller
{
    public function show(RestaurantContext $context, RestaurantStripeConnection $service): JsonResponse
    {
        return response()->json(['data' => $service->status(Restaurant::findOrFail($context->id()))])->header('Cache-Control', 'no-store');
    }

    public function showRestaurant(Restaurant $restaurant, RestaurantStripeConnection $service): JsonResponse
    {
        return response()->json(['data' => $service->status($restaurant)])->header('Cache-Control', 'no-store');
    }

    public function start(Request $request, RestaurantContext $context, RestaurantStripeConnection $service): JsonResponse
    {
        return $this->onboard($request, Restaurant::findOrFail($context->id()), $service, false);
    }

    public function startRestaurant(Request $request, Restaurant $restaurant, RestaurantStripeConnection $service): JsonResponse
    {
        return $this->onboard($request, $restaurant, $service, true);
    }

    private function onboard(Request $request, Restaurant $restaurant, RestaurantStripeConnection $service, bool $superAdmin): JsonResponse
    {
        $data = $request->validate(['country' => ['sometimes', 'required', 'in:US,MX'], 'restaurant_id' => ['missing'], 'stripe_account_id' => ['missing'], 'return_url' => ['missing'], 'refresh_url' => ['missing']]);

        return response()->json($service->start($restaurant, $data['country'] ?? null, $superAdmin))->header('Cache-Control', 'no-store');
    }
}
