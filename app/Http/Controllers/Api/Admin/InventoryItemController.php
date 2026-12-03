<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\InventoryFilterRequest;
use App\Http\Requests\Inventory\InventoryItemRequest;
use App\Http\Resources\InventoryItemResource;
use App\Models\InventoryAdjustment;
use App\Models\InventoryItem;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class InventoryItemController extends Controller
{
    public function index(InventoryFilterRequest $request): AnonymousResourceCollection
    {
        return InventoryItemResource::collection(InventoryItem::when($request->filled('search'), fn ($query) => $query->where('name', 'like', '%'.$request->string('search')->trim().'%'))->orderBy('name')->orderBy('id')->paginate(20));
    }

    public function store(InventoryItemRequest $request): JsonResponse
    {
        return (new InventoryItemResource(InventoryItem::create($request->validated())))->response()->setStatusCode(201);
    }

    public function show(InventoryItem $inventoryItem): InventoryItemResource
    {
        return new InventoryItemResource($inventoryItem);
    }

    public function update(InventoryItemRequest $request, InventoryItem $inventoryItem): InventoryItemResource
    {
        return DB::transaction(function () use ($request, $inventoryItem) {
            $inventoryItem = InventoryItem::whereKey($inventoryItem->id)->lockForUpdate()->firstOrFail();
            $before = $inventoryItem->current_stock;
            $inventoryItem->update($request->validated());
            $delta = BigDecimal::of($inventoryItem->current_stock)->minus($before);
            if (! $delta->isZero()) {
                InventoryAdjustment::create(['inventory_item_id' => $inventoryItem->id, 'registered_by_employee_id' => $request->user()->employee->user_id, 'quantity' => (string) $delta, 'stock_before' => $before, 'stock_after' => $inventoryItem->current_stock, 'reason' => __('Actualización de existencia absoluta')]);
            }

            return new InventoryItemResource($inventoryItem->refresh());
        });
    }

    public function destroy(InventoryItem $inventoryItem): Response
    {
        DB::transaction(function () use ($inventoryItem) {
            InventoryItem::whereKey($inventoryItem->id)->lockForUpdate()->firstOrFail()->delete();
        });

        return response()->noContent();
    }
}
