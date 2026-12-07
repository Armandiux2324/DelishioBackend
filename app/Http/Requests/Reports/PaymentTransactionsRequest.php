<?php

namespace App\Http\Requests\Reports;

use Illuminate\Validation\Rule;

class PaymentTransactionsRequest extends ReportDateRangeRequest
{
    public function rules(): array
    {
        return [...parent::rules(), 'payment_type' => ['sometimes', 'required', Rule::in(['cash', 'card', 'transfer', 'online'])]];
    }
}
