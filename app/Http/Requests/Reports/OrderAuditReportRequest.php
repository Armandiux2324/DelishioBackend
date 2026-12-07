<?php

namespace App\Http\Requests\Reports;

use App\Support\RestaurantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Rule;

class OrderAuditReportRequest extends ReportDateRangeRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        $report = $this->route('report');
        $restaurantId = app(RestaurantContext::class)->id();

        if (in_array($report, ['courtesies', 'discounts', 'taxes-and-exemptions', 'tips', 'cancellations'], true)) {
            $rules['employee_id'] = ['sometimes', 'bail', 'required', 'integer', 'min:1',
                Rule::exists('employees', 'user_id')->where('restaurant_id', $restaurantId)];
        }
        if (in_array($report, ['discounts', 'tips', 'cancellations'], true)) {
            $rules['role'] = ['sometimes', 'required', Rule::in(['admin', 'waiter', 'chef'])];
        }
        if (in_array($report, ['profit-margins', 'cancellations'], true)) {
            $rules['menu_item_id'] = ['sometimes', 'bail', 'required', 'integer', 'min:1',
                Rule::exists('menu_items', 'id')->where(fn (Builder $items) => $items->whereIn('category_id',
                    fn (Builder $categories) => $categories->from('categories')
                        ->join('super_categories', 'categories.super_category_id', '=', 'super_categories.id')
                        ->where('super_categories.restaurant_id', $restaurantId)->select('categories.id')))];
        }

        return $rules;
    }
}
