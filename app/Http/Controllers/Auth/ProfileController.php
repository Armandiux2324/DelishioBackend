<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangeAdminPinRequest;
use App\Http\Requests\Auth\UpdateProfileRequest;
use App\Models\Employee;
use App\Models\Restaurant;
use App\Models\User;
use App\Services\AdminPinAuthorization;
use App\Support\RestaurantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    public function updatePin(ChangeAdminPinRequest $request, RestaurantContext $context): JsonResponse
    {
        return DB::transaction(function () use ($request, $context) {
            Restaurant::whereKey($context->id())->lockForUpdate()->firstOrFail();
            $employee = Employee::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $user = User::whereKey($employee->user_id)->lockForUpdate()->firstOrFail();
            $user->setRelation('employee', $employee);
            $user->ensureCanAccess();
            abort_unless($employee->role === 'admin', 403);
            if (! Hash::check($request->validated('password'), $user->password)) {
                throw ValidationException::withMessages(['password' => __('Contraseña incorrecta')]);
            }
            $pin = $request->validated('pin');
            if (app(AdminPinAuthorization::class)->matchingAdmins($pin, $employee->user_id)->isNotEmpty()) {
                throw ValidationException::withMessages(['pin' => __('Este PIN ya está asignado a otro administrador del restaurante.')]);
            }
            $employee->update(['pin' => $pin]);
            $user->tokens()->delete();
            $user->verificationCodes()->where('used', false)->update(['used' => true]);

            return response()->json(['message' => __('PIN actualizado. Inicia sesión de nuevo.')]);
        });
    }

    public function show(Request $request): User
    {
        $user = $request->user();

        return $user->user_type === 'customer' ? $user->loadMissing('customer') : $user;
    }

    public function update(UpdateProfileRequest $request): User
    {
        try {
            return DB::transaction(function () use ($request) {
                $id = $request->user()->id;
                // Match the employee administration lock order when both rows can change.
                $employee = $request->user()->user_type === 'employee'
                    ? Employee::whereKey($id)->lockForUpdate()->firstOrFail() : null;
                $user = User::whereKey($id)->lockForUpdate()->firstOrFail();
                if ($employee !== null) {
                    $user->setRelation('employee', $employee);
                }
                $user->ensureCanAccess();
                $user->update($request->safe()->only(['name', 'username', 'locale']));

                $phone = $request->safe()->only(['phone']);
                if ($phone !== []) {
                    if ($employee !== null) {
                        $employee->update($phone);
                    } else {
                        $user->customer()->updateOrCreate([], $phone);
                    }
                }

                return $user->user_type === 'customer' ? $user->load('customer') : $user;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (! $request->has('username')) {
                throw $exception;
            }

            throw ValidationException::withMessages(['username' => trans('validation.unique', ['attribute' => 'username'])]);
        }
    }
}
