<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ExternalPlatformSale\StoreExternalPlatformSaleRequest;
use App\Http\Resources\ExternalPlatformSaleResource;
use App\Models\ExternalPlatformSale;
use App\Models\MenuItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExternalPlatformSaleController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return ExternalPlatformSaleResource::collection(ExternalPlatformSale::with('items')
            ->orderByDesc('sale_date')->orderByDesc('id')->paginate(20));
    }

    public function show(ExternalPlatformSale $externalPlatformSale): ExternalPlatformSaleResource
    {
        return new ExternalPlatformSaleResource($externalPlatformSale->load('items'));
    }

    public function store(StoreExternalPlatformSaleRequest $request): JsonResponse
    {
        return $this->persist($request);
    }

    public function update(StoreExternalPlatformSaleRequest $request, ExternalPlatformSale $externalPlatformSale): JsonResponse
    {
        return $this->persist($request, $externalPlatformSale);
    }

    public function destroy(ExternalPlatformSale $externalPlatformSale): JsonResponse
    {
        DB::transaction(function () use ($externalPlatformSale) {
            $sale = ExternalPlatformSale::whereKey($externalPlatformSale->id)->lockForUpdate()->firstOrFail();
            $sale->items()->delete();
            $sale->delete();
        });

        return response()->json(null, 204);
    }

    private function persist(StoreExternalPlatformSaleRequest $request, ?ExternalPlatformSale $sale = null): JsonResponse
    {
        return DB::transaction(function () use ($request, $sale) {
            $creating = $sale === null;
            if (! $creating) {
                $sale = ExternalPlatformSale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            }
            $data = $request->validated();
            $menuIds = collect($data['items'])->pluck('menu_item_id')->filter()->unique()->sort()->values();
            $menus = MenuItem::whereIn('id', $menuIds)->orderBy('id')->lockForUpdate()->pluck('id');
            $historical = $sale?->items()->pluck('menu_item_id') ?? collect();
            if ($menuIds->diff($menus)->diff($historical)->isNotEmpty()) {
                throw ValidationException::withMessages(['items' => __('Hay elementos de menú que ya no están disponibles.')]);
            }
            $attributes = [
                'platform' => $data['platform'], 'total_amount' => $data['total_amount'], 'commission_amount' => $data['commission_amount'],
                'sale_date' => $data['sale_date'] ?? $sale?->sale_date ?? now(),
            ];
            if ($creating) {
                $sale = ExternalPlatformSale::create([...$attributes, 'registered_by_employee_id' => $request->user()->employee->user_id]);
            } else {
                $sale->update($attributes);
                $sale->items()->delete();
            }
            $sale->items()->createMany($data['items']);

            return (new ExternalPlatformSaleResource($sale->load('items')))->response()->setStatusCode($creating ? 201 : 200);
        });
    }
}
