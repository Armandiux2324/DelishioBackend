<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SuperCategoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'restaurant_id' => $this->restaurant_id,
            'name' => $this->name,
            'tax_class_id' => $this->tax_class_id,
            'active' => (bool) $this->active,
            'categories_count' => $this->whenCounted('categories'),
        ];
    }
}
