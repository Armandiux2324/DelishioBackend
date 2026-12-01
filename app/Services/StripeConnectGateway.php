<?php

namespace App\Services;

use App\Models\AdvanceOrderPayment;
use App\Models\Restaurant;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;
use Stripe\HttpClient\CurlClient;
use Stripe\PaymentIntent;
use Stripe\Refund;
use Stripe\StripeClient;
use Stripe\V2\Core\Account;
use Stripe\V2\Core\AccountLink;

class StripeConnectGateway
{
    public function configured(): bool
    {
        $mode = config('services.stripe.livemode') ? 'live' : 'test';

        return preg_match('/\A(?:sk|rk)_'.$mode.'_/', (string) config('services.stripe.secret')) === 1
            && str_starts_with((string) config('services.stripe.publishable_key'), 'pk_'.$mode.'_')
            && str_starts_with((string) config('services.stripe.webhook_secret'), 'whsec_')
            && filled(config('app.key'));
    }

    public function retrieveAccount(string $id): Account
    {
        return $this->request(fn (StripeClient $stripe) => $stripe->v2->core->accounts->retrieve($id, ['include' => ['configuration.merchant', 'identity', 'requirements']]));
    }

    public function provisionAccount(Restaurant $restaurant, string $country): Account
    {
        return $this->request(function (StripeClient $stripe) use ($restaurant, $country) {
            $mode = config('services.stripe.livemode') ? 'live' : 'test';
            $key = (string) config('app.key');
            abort_if($key === '', 503, __('Stripe no está configurado.'));
            $signature = hash_hmac('sha256', $restaurant->id.':'.$mode, $key);
            $found = null;
            // Recover an account even if the create response or DB commit was lost beyond Stripe's idempotency window.
            foreach ($stripe->v2->core->accounts->all(['limit' => 20])->autoPagingIterator() as $account) {
                if (($account->metadata->delishio_restaurant_id ?? null) === (string) $restaurant->id
                    && ($account->metadata->delishio_mode ?? null) === $mode
                    && $this->validBinding($account, $restaurant->id, $mode)) {
                    abort_if($found !== null, 409, __('Hay más de una cuenta Stripe asociada. Solicita una revisión.'));
                    $found = $account;
                }
            }
            if ($found !== null) {
                return $found;
            }

            return $stripe->v2->core->accounts->create(['display_name' => $restaurant->name,
                'identity' => ['country' => $country], 'dashboard' => 'full',
                'defaults' => ['responsibilities' => ['fees_collector' => 'stripe', 'losses_collector' => 'stripe']],
                'configuration' => ['merchant' => ['capabilities' => ['card_payments' => ['requested' => true]]]],
                'metadata' => ['delishio_restaurant_id' => (string) $restaurant->id, 'delishio_mode' => $mode, 'delishio_signature' => $signature],
                'include' => ['configuration.merchant', 'identity', 'requirements']],
                ['idempotency_key' => 'delishio-account-v2-'.$restaurant->id.'-'.$mode.'-'.$country]);
        });
    }

    private function validBinding(Account $account, int $restaurantId, string $mode): bool
    {
        // Account owners can edit metadata; only server-signed bindings may recover a lost local assignment.
        $signature = $account->metadata->delishio_signature ?? '';
        if (! is_string($signature) || $signature === '') {
            return false;
        }
        foreach (array_filter([config('app.key'), ...config('app.previous_keys', [])]) as $key) {
            if (hash_equals(hash_hmac('sha256', $restaurantId.':'.$mode, $key), $signature)) {
                return true;
            }
        }

        return false;
    }

    public function onboardingLink(string $id, string $returnUrl, string $refreshUrl): AccountLink
    {
        return $this->request(fn (StripeClient $stripe) => $stripe->v2->core->accountLinks->create([
            'account' => $id, 'use_case' => ['type' => 'account_onboarding',
                'account_onboarding' => ['return_url' => $returnUrl, 'refresh_url' => $refreshUrl,
                    'collection_options' => ['fields' => 'eventually_due']]],
        ]));
    }

    public function assertReady(string $id, int $restaurantId): void
    {
        abort_unless($this->configured(), 503, __('Stripe no está configurado.'));
        $account = $this->retrieveAccount($id);
        abort_if(! empty($account->metadata->delishio_mode) && $account->metadata->delishio_mode !== (config('services.stripe.livemode') ? 'live' : 'test'), 409, __('La cuenta Stripe pertenece a otro entorno.'));
        abort_if(! empty($account->metadata->delishio_restaurant_id) && $account->metadata->delishio_restaurant_id !== (string) $restaurantId, 409, __('La cuenta Stripe no corresponde al restaurante.'));
        abort_unless(! ($account->closed ?? false) && ($account->configuration->merchant->capabilities->card_payments->status ?? null) === 'active'
            && ($account->configuration->merchant->capabilities->stripe_balance->payouts->status ?? null) === 'active', 409, __('El restaurante todavía no tiene habilitados los cobros en línea.'));
    }

    public function createIntent(AdvanceOrderPayment $payment): PaymentIntent
    {
        // Version the changed request so cached failures from explicit payment methods cannot block retries.
        return $this->request(fn (StripeClient $stripe) => $stripe->paymentIntents->create([
            'amount' => $this->minorUnits($payment->amount), 'currency' => strtolower($payment->currency),
            'capture_method' => 'manual', 'metadata' => ['delishio_order_id' => (string) $payment->order_id],
        ], ['stripe_account' => $payment->stripe_account_id, 'idempotency_key' => 'delishio-intent-dynamic-'.$payment->request_key]));
    }

    public function retrieveIntent(AdvanceOrderPayment $payment): PaymentIntent
    {
        return $this->request(fn (StripeClient $stripe) => $stripe->paymentIntents->retrieve($payment->payment_intent_id, [],
            ['stripe_account' => $payment->stripe_account_id]));
    }

    public function captureIntent(AdvanceOrderPayment $payment): PaymentIntent
    {
        $intent = $this->retrieveIntent($payment);
        if ($intent->status === 'succeeded') {
            return $intent;
        }
        abort_unless($intent->status === 'requires_capture', 409, __('La autorización de pago ya no está disponible.'));

        return $this->request(fn (StripeClient $stripe) => $stripe->paymentIntents->capture($payment->payment_intent_id, [],
            ['stripe_account' => $payment->stripe_account_id, 'idempotency_key' => 'delishio-capture-'.$payment->request_key]));
    }

    public function voidIntent(AdvanceOrderPayment $payment): PaymentIntent
    {
        $intent = $this->retrieveIntent($payment);
        if (in_array($intent->status, ['canceled', 'succeeded'], true)) {
            return $intent;
        }

        return $this->request(fn (StripeClient $stripe) => $stripe->paymentIntents->cancel($payment->payment_intent_id, [],
            ['stripe_account' => $payment->stripe_account_id, 'idempotency_key' => 'delishio-void-'.$payment->request_key]));
    }

    public function refund(AdvanceOrderPayment $payment): Refund
    {
        return $this->request(function (StripeClient $stripe) use ($payment) {
            $options = ['stripe_account' => $payment->stripe_account_id];
            $failedReference = null;
            if ($payment->refund_reference !== null) {
                $prior = $stripe->refunds->retrieve($payment->refund_reference, [], $options);
                if (! in_array($prior->status, ['failed', 'canceled'], true)) {
                    return $prior;
                }
                $failedReference = $prior->id;
            }
            // Recover a refund whose HTTP response or database commit was lost, even after Stripe's idempotency window.
            $refunded = 0;
            $last = null;
            foreach ($stripe->refunds->all(['payment_intent' => $payment->payment_intent_id, 'limit' => 100], $options)->autoPagingIterator() as $refund) {
                if ($refund->status === 'succeeded') {
                    $refunded += $refund->amount;
                    $last = $refund;
                }
                $ours = ($refund->metadata->delishio_payment_id ?? null) === (string) $payment->id;
                if ($ours && in_array($refund->status, ['failed', 'canceled'], true)) {
                    $failedReference ??= $refund->id;
                }
                if (! in_array($refund->status, ['failed', 'canceled'], true)
                    && ($ours || $refund->amount === $this->minorUnits($payment->amount))) {
                    return $refund;
                }
            }
            if ($refunded >= $this->minorUnits($payment->amount) && $last !== null) {
                return $last;
            }

            return $stripe->refunds->create(['payment_intent' => $payment->payment_intent_id,
                'metadata' => ['delishio_payment_id' => (string) $payment->id]],
                $options + ['idempotency_key' => 'delishio-refund-'.$payment->request_key.'-'.($failedReference ?? 'initial')]);
        });
    }

    public function minorUnits(string $amount): int
    {
        return BigDecimal::of($amount)->multipliedBy(100)->toInt();
    }

    private function request(Closure $callback): mixed
    {
        $secret = config('services.stripe.secret');
        abort_unless(is_string($secret) && $secret !== '', 503, __('Stripe no está configurado.'));
        $live = preg_match('/\A(?:sk|rk)_live_/', $secret) === 1;
        $test = preg_match('/\A(?:sk|rk)_test_/', $secret) === 1;
        abort_unless(($live || $test) && $live === config('services.stripe.livemode'), 503, __('El modo de Stripe no coincide con la clave configurada.'));
        CurlClient::instance()->setConnectTimeout(5)->setTimeout(15);
        try {
            return $callback(new StripeClient(['api_key' => $secret, 'max_network_retries' => 2]));
        } catch (ApiErrorException $exception) {
            $code = $exception->getStripeCode();
            Log::warning('stripe_request_failed', ['stripe_code' => $code, 'http_status' => $exception->getHttpStatus(), 'request_id' => $exception->getRequestId()]);
            $message = match (true) {
                $exception->getHttpStatus() === 401 || $exception->getHttpStatus() === 403 => 'La clave de Stripe no tiene acceso a esta operación. El responsable de Delishio debe revisar las credenciales y sus permisos.',
                in_array($code, ['platform_registration_required', 'connect_profile_not_submitted', 'account_create_activation_required', 'accounts_v2_access_blocked', 'non_connect_platform_accounts_v2_access_blocked', 'connect_identity_not_verified', 'cannot_create_connected_account'], true) => 'Completa la configuración de Connect de Delishio en Stripe antes de conectar restaurantes.',
                in_array($code, ['cross_border_connected_account_creation_not_allowed', 'capability_not_available_in_country', 'capability_not_available_in_platform_country'], true) => 'Stripe no admite esta combinación de país del restaurante y plataforma. Revisa la configuración de Connect.',
                default => 'No se pudo completar la operación con Stripe. Intenta nuevamente.',
            };
            abort(503, __($message));
        }
    }
}
