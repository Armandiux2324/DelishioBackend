<?php

namespace App\Models;

use App\Models\Builders\RestaurantBuilder;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['inventory_item_id', 'registered_by_employee_id', 'quantity', 'stock_before', 'stock_after', 'reason'])]
class InventoryAdjustment extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'stock_before' => 'decimal:3', 'stock_after' => 'decimal:3', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::addGlobalScope('restaurant', fn (Builder $query) => $query->whereHas('inventoryItem'));
        static::creating(function (InventoryAdjustment $adjustment) {
            abort_unless(InventoryItem::whereKey($adjustment->inventory_item_id)->exists(), 403);
            abort_unless(Employee::whereKey($adjustment->registered_by_employee_id)->where('role', 'admin')->exists(), 403);
        });
        static::updating(fn () => abort(403));
        static::deleting(fn () => abort(403));
    }

    public function newEloquentBuilder($query): RestaurantBuilder
    {
        return new RestaurantBuilder($query);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class)->withTrashed();
    }
}
