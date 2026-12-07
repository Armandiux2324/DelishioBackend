<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RestaurantResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ubereats_url' => $this->ubereats_url,
            'didi_url' => $this->didi_url,
            'rappi_url' => $this->rappi_url,
            'doordash_url' => $this->doordash_url,
            'name' => $this->name,
            'description' => $this->description,
            'address' => $this->address,
            'phone' => $this->phone,
            'logo_url' => $this->logo_url,
            'schedule' => $this->schedule,
            'currency' => $this->currency,
            'status' => $this->status,
            'stripe_account_id' => $this->when($request->user()?->user_type === 'super_admin', fn () => $this->stripe_account_id),
            'created_at' => $this->created_at,
        ];
    }
}
