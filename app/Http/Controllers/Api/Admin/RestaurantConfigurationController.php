<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Restaurant\UpdateRestaurantConfigurationRequest;
use App\Http\Resources\RestaurantConfigurationResource;
use App\Models\CashRegister;
use App\Models\Restaurant;
use App\Support\RestaurantContext;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class RestaurantConfigurationController extends Controller
{
    public function show(RestaurantContext $context): RestaurantConfigurationResource
    {
        return new RestaurantConfigurationResource(Restaurant::findOrFail($context->id()));
    }

    public function update(UpdateRestaurantConfigurationRequest $request, RestaurantContext $context): RestaurantConfigurationResource
    {
        $path = null;
        try {
            return DB::transaction(function () use ($request, $context, &$path) {
                $restaurant = Restaurant::whereKey($context->id())->lockForUpdate()->firstOrFail();
                $data = $request->safe()->except(['logo']);
                if ($restaurant->loyalty_enabled && array_key_exists('loyalty_enabled', $data) && ! $data['loyalty_enabled']) {
                    unset($data['loyalty_factor'], $data['loyalty_redeem_value']);
                }
                $restaurant->fill($data);
                abort_if($restaurant->isDirty('currency') && CashRegister::exists(), 409, __('La moneda no se puede cambiar después de abrir una caja.'));

                // Valida el estado final bajo bloqueo: los PATCH parciales pueden conservar valores guardados.
                $rules = [];
                foreach (['loyalty_factor' => 'loyalty_enabled', 'loyalty_redeem_value' => 'loyalty_enabled', 'dual_pricing_percentage' => 'dual_pricing_enabled'] as $field => $flag) {
                    if ($field === 'dual_pricing_percentage' && ! $restaurant->dual_pricing_enabled) {
                        // Disabling must also work for out-of-range percentages stored before the limit.
                        continue;
                    }
                    $rules[$field] = [...$request->rules()[$field], Rule::requiredIf($restaurant->$flag)];
                }
                Validator::make($restaurant->getAttributes(), $rules)->validate();
                if ($restaurant->loyalty_enabled && ! BigDecimal::of($restaurant->loyalty_factor)->isLessThan($restaurant->loyalty_redeem_value)) {
                    throw ValidationException::withMessages(['loyalty_factor' => __('El factor debe ser menor que el valor de canje: el regreso debe ser menor al 100 %.')]);
                }
                if ($request->hasFile('logo')) {
                    $path = $request->file('logo')->store('logos/'.$restaurant->id.'-'.Str::limit(Str::slug($restaurant->name), 60, ''), 'public');
                    if ($path === false) {
                        throw new \RuntimeException('Unable to store the restaurant logo.');
                    }
                    $restaurant->logo_url = Storage::disk('public')->url($path);
                }
                $restaurant->save();

                return new RestaurantConfigurationResource($restaurant->refresh());
            });
        } catch (Throwable $exception) {
            if (is_string($path)) {
                Storage::disk('public')->delete($path);
            }
            throw $exception;
        }
    }
}
