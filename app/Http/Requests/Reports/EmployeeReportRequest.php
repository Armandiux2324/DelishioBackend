<?php

namespace App\Http\Requests\Reports;

use App\Support\RestaurantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Rule;

class EmployeeReportRequest extends ReportDateRangeRequest
{
    public function rules(): array
    {
        $rules = parent::rules();

        if ($this->route('report') === 'employee-product-sales') {
            $restaurantId = app(RestaurantContext::class)->id();
            $rules['menu_item_id'] = ['sometimes', 'bail', 'required', 'integer', 'min:1',
                Rule::exists('menu_items', 'id')->where(fn (Builder $items) => $items->whereIn('category_id',
                    fn (Builder $categories) => $categories->from('categories')
                        ->join('super_categories', 'categories.super_category_id', '=', 'super_categories.id')
                        ->where('super_categories.restaurant_id', $restaurantId)->select('categories.id')))];
        }

        return $rules + [
            'employee_id' => ['sometimes', 'required', 'integer', Rule::exists('employees', 'user_id')
                ->where('restaurant_id', app(RestaurantContext::class)->id())],
            'role' => ['sometimes', 'required', Rule::in(['admin', 'waiter', 'chef'])],
        ];
    }
}
