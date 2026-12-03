<?php

namespace App\Http\Requests\Inventory;

use Illuminate\Foundation\Http\FormRequest;

class InventoryAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['direction' => ['required', 'in:in,out'], 'quantity' => ['required', 'numeric', 'gt:0', 'max:999999999.999', 'decimal:0,3'], 'reason' => ['required', 'string', 'max:255', 'regex:/\S/'], 'registered_by_employee_id' => ['missing'], 'restaurant_id' => ['missing'], 'current_stock' => ['missing']];
    }
}
