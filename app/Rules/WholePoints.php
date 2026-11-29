<?php

namespace App\Rules;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class WholePoints implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            BigDecimal::of((string) $value)->toScale(0, RoundingMode::Unnecessary);
        } catch (\Throwable) {
            $fail(__('Los puntos deben ser enteros.'));
        }
    }
}
