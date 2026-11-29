<?php

namespace App\Models;

use App\Models\Concerns\BelongsToRestaurant;
use App\Rules\WholePoints;
use Database\Factories\LoyaltyBalanceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Validator;

#[Fillable(['customer_id', 'restaurant_id', 'points_balance'])]
class LoyaltyBalance extends Model
{
    /** @use HasFactory<LoyaltyBalanceFactory> */
    use BelongsToRestaurant, HasFactory;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['points_balance' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::saving(function (LoyaltyBalance $balance) {
            Validator::make(['points_balance' => $balance->getAttributes()['points_balance'] ?? 0], ['points_balance' => ['numeric', 'min:0', new WholePoints]])->validate();
            abort_if($balance->exists && $balance->isDirty('customer_id'), 403);
            abort_unless(Customer::whereKey($balance->customer_id)->whereHas('user', fn ($query) => $query->where('user_type', 'customer'))->exists(), 403);
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id', 'user_id');
    }

    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class)->withTrashed();
    }
}
