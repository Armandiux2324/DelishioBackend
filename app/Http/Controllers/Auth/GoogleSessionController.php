<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Mail\SendVerificationCode;
use App\Models\Customer;
use App\Models\User;
use App\Models\VerificationCode;
use App\Services\GoogleIdentity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GoogleSessionController extends Controller
{
    public function challenge(): JsonResponse
    {
        $clientId = config('services.google.client_id');
        abort_unless(is_string($clientId) && $clientId !== '', 503, __('Google no está disponible.'));
        $nonce = Str::random(64);
        Cache::put('google-nonce:'.hash('sha256', $nonce), true, now()->addMinutes(5));

        return response()->json(['client_id' => $clientId, 'nonce' => $nonce])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, GoogleIdentity $identity): JsonResponse
    {
        $data = $request->validate(['credential' => ['required', 'string', 'max:12000'], 'nonce' => ['required', 'string', 'size:64']]);
        $key = 'google-nonce:'.hash('sha256', $data['nonce']);
        abort_unless(Cache::has($key), 401, __('El acceso con Google expiró. Intenta de nuevo.'));
        $claims = $identity->verify($data['credential'], $data['nonce']);
        $result = Cache::lock($key.':lock', 10)->block(5, function () use ($key, $claims) {
            abort_unless(Cache::pull($key), 401, __('El acceso con Google expiró. Intenta de nuevo.'));
            $user = User::withTrashed()->where('google_subject', $claims['sub'])->first();
            if ($user) {
                $this->ensureCustomer($user);
                abort_unless(hash_equals($user->google_subject, $claims['sub']), 401);

                return $user;
            }
            $user = User::withTrashed()->whereRaw('LOWER(email) = ?', [$claims['email']])->first();
            if ($user) {
                $this->ensureCustomer($user);
                abort_if($user->google_subject !== null, 409, __('La cuenta ya está vinculada con otro acceso de Google.'));
            }
            $ticket = Str::random(64);
            Cache::put('google-pending:'.hash('sha256', $ticket), ['user_id' => $user?->id, ...$claims], now()->addMinutes(5));

            return ['google_action' => $user ? 'link' : 'register', 'ticket' => $ticket, 'name' => $claims['name'], 'email' => $claims['email']];
        });

        return $result instanceof User ? app(AuthenticatedSessionController::class)->respondWithSession($result) : response()->json($result)->header('Cache-Control', 'no-store');
    }

    public function complete(Request $request): JsonResponse
    {
        $request->validate(['ticket' => ['required', 'string', 'size:64']]);
        $key = 'google-pending:'.hash('sha256', $request->input('ticket'));
        $user = Cache::lock($key.':lock', 15)->block(5, function () use ($request, $key) {
            $pending = Cache::get($key);
            abort_unless(is_array($pending), 401, __('El acceso con Google expiró. Intenta de nuevo.'));
            $attempts = 'google-link:'.($pending['user_id'] ?? hash('sha256', $pending['sub']));
            abort_if(RateLimiter::tooManyAttempts($attempts, 5), 429, __('Demasiados intentos. Intenta de nuevo más tarde.'));
            $rules = $pending['user_id'] === null ? (new RegisterRequest)->rules() : ['password' => ['required', 'string']];
            unset($rules['email']);
            $data = $request->validate($rules + array_fill_keys(['email', 'google_subject', 'user_type', 'user_id', 'active', 'email_verified_at'], ['missing']));
            // A database cache counter must survive the rollback of a failed user transaction.
            if ($pending['user_id'] !== null) {
                $candidate = User::withTrashed()->findOrFail($pending['user_id']);
                $this->ensureCustomer($candidate);
                if (! Hash::check($data['password'], $candidate->password)) {
                    RateLimiter::hit($attempts, 300);
                    throw ValidationException::withMessages(['password' => __('Contraseña incorrecta')]);
                }
            }
            try {
                $user = DB::transaction(function () use ($pending, $data, $attempts) {
                    if ($pending['user_id'] !== null) {
                        $user = User::withTrashed()->whereKey($pending['user_id'])->lockForUpdate()->firstOrFail();
                        $this->ensureCustomer($user);
                        abort_unless(strtolower($user->email) === $pending['email'] && ($user->google_subject === null || $user->google_subject === $pending['sub']), 409);
                        abort_if(RateLimiter::tooManyAttempts($attempts, 5), 429);
                        if (! Hash::check($data['password'], $user->password)) {
                            throw ValidationException::withMessages(['password' => __('Contraseña incorrecta')]);
                        }
                    } else {
                        abort_if(User::withTrashed()->whereRaw('LOWER(email) = ?', [$pending['email']])->exists(), 409, __('La cuenta ya existe. Intenta de nuevo.'));
                        $user = User::create(['name' => trim($data['name']), 'username' => $data['username'] ?? null,
                            'email' => $pending['email'], 'password' => $data['password'], 'locale' => $data['locale'] ?? app()->getLocale(), 'user_type' => 'customer']);
                        $user->forceFill(['email_verified_at' => $pending['authoritative'] ? now() : null]);
                        Customer::create(['user_id' => $user->id, 'phone' => $data['phone']]);
                    }
                    $user->forceFill(['google_subject' => $pending['sub']])->save();

                    return $user->refresh();
                });
            } catch (UniqueConstraintViolationException) {
                abort(409, __('La cuenta ya existe. Intenta de nuevo.'));
            }
            Cache::forget($key);
            RateLimiter::clear($attempts);

            return $user;
        });
        if (! $user->email_verified_at) {
            app()->setLocale($user->preferredLocale());
            $verification = VerificationCode::generate($user->id, 'email_verification');
            Mail::to($user)->send(new SendVerificationCode($verification->code, 'Verifica tu cuenta'));

            return response()->json(['verification_required' => true, 'email' => $user->email]);
        }

        return app(AuthenticatedSessionController::class)->respondWithSession($user);
    }

    private function ensureCustomer(User $user): void
    {
        abort_unless(! $user->trashed() && $user->user_type === 'customer' && $user->customer()->exists(), 403, __('Google está disponible solo para Clientes.'));
        $user->ensureCanAccess();
    }
}
