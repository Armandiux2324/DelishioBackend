<?php

namespace App\Http\Requests\Restaurant;

use App\Models\Restaurant;
use Illuminate\Foundation\Http\FormRequest;

class UpdateRestaurantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * RFSA-003 - Edición de Restaurante: información general, no toca
     * al administrador ni los campos de RFA-055 (eso lo configura el
     * propio Administrador, no el Super Administrador).
     */
    public function rules(): array
    {
        return [
            ...Restaurant::deliveryLinkRules(),
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'address' => ['sometimes', 'required', 'string', 'max:255'],
            'phone' => ['sometimes', 'required', 'string', 'max:20'],
            'logo_url' => ['sometimes', 'nullable', 'url:http,https', 'max:255'],
            'logo' => ['sometimes', 'required', 'image', 'mimes:jpg,jpeg,png', 'extensions:jpg,jpeg,png', 'max:2048'],
            'stripe_account_id' => ['missing'],
        ];
    }
}
