<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderItemReturnResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_item_id' => $this->order_item_id,
            'order_id' => $this->item->order_id,
            'source' => $this->item->order->source,
            'menu_item_id' => $this->item->menu_item_id,
            'menu_item_name' => $this->item->menuItem?->name,
            'modifiers' => $this->item->modifiers,
            'quantity' => $this->quantity,
            'amount' => $this->amount,
            'tax_amount' => $this->tax_amount,
            'reason' => $this->reason,
            'returned_at' => $this->returned_at,
            'recorded_by_employee_id' => $this->recorded_by_employee_id,
            'recorded_by_name' => $this->recordedBy?->user?->name,
            'created_at' => $this->created_at,
        ];
    }
}
