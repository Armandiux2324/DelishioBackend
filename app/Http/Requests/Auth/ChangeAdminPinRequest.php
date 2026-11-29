<?php

namespace App\Http\Requests\Auth;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ChangeAdminPinRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->user_type === 'employee' && $this->user()->employee?->role === 'admin';
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'password' => ['required', 'string'],
            'pin' => ['required', 'string', 'regex:/\A[0-9]{4,6}\z/', 'confirmed'],
            'user_id' => ['missing'],
            'employee_id' => ['missing'],
            'restaurant_id' => ['missing'],
        ];
    }
}
