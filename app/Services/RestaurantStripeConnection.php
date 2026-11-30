<?php

namespace App\Services;

use App\Models\Restaurant;
use Illuminate\Support\Facades\DB;
use Stripe\Account;

class RestaurantStripeConnection
{
    public function __construct(private StripeConnectGateway $gateway) {}

    public function status(Restaurant $restaurant): array
    {
        $configured = $this->gateway->configured();
        $account = $configured && $restaurant->stripe_account_id ? $this->gateway->retrieveAccount($restaurant->stripe_account_id) : null;
        if ($account) {
            $this->checkOwner($restaurant, $account);
        }
        $ready = $account && ($account->charges_enabled ?? false) && ($account->payouts_enabled ?? false)
            && ($account->capabilities->card_payments ?? null) === 'active';
        $dashboard = $account->controller->stripe_dashboard->type ?? ($account->type ?? null);

        return ['platform_configured' => $configured, 'connected' => $restaurant->stripe_account_id !== null,
            'account_id' => $restaurant->stripe_account_id, 'ready' => (bool) $ready,
            'charges_enabled' => (bool) ($account->charges_enabled ?? false), 'payouts_enabled' => (bool) ($account->payouts_enabled ?? false),
            'details_submitted' => (bool) ($account->details_submitted ?? false), 'country' => $account->country ?? null,
            'mode' => config('services.stripe.livemode') ? 'live' : 'test',
            'dashboard_url' => in_array($dashboard, ['full', 'standard'], true) ? 'https://dashboard.stripe.com/' : ($dashboard === 'express' ? 'https://connect.stripe.com/express_login' : null)];
    }

    public function start(Restaurant $restaurant, ?string $country, bool $superAdmin): array
    {
        abort_unless($this->gateway->configured(), 503, __('Stripe no está configurado.'));
        $base = rtrim((string) config('services.stripe.frontend_url'), '/');
        $url = parse_url($base);
        abort_unless(is_array($url) && ! empty($url['host']) && ! isset($url['user']) && ! isset($url['query']) && ! isset($url['fragment'])
            && in_array($url['scheme'] ?? '', config('services.stripe.livemode') ? ['https'] : ['http', 'https'], true), 503, __('Configura la URL pública de la aplicación.'));
        $restaurant = DB::transaction(function () use ($restaurant, $country) {
            $restaurant = Restaurant::whereKey($restaurant->id)->lockForUpdate()->firstOrFail();
            abort_unless($restaurant->status === 'active', 409, __('Restaurante no disponible'));
            if (! $restaurant->stripe_account_id) {
                abort_unless(in_array($country, ['US', 'MX'], true), 422, __('Selecciona el país del restaurante.'));
                $account = $this->gateway->provisionAccount($restaurant, $country);
                $this->checkOwner($restaurant, $account);
                $restaurant->update(['stripe_account_id' => $account->id]);
            }

            return $restaurant;
        });
        // Persist the account before generating a short-lived link, so link failures never create a second account.
        $account = $this->gateway->retrieveAccount($restaurant->stripe_account_id);
        $this->checkOwner($restaurant, $account);
        $path = $superAdmin ? '/super-admin?stripe_restaurant='.$restaurant->id.'&stripe=' : '/admin/settings?stripe=';
        $link = $this->gateway->onboardingLink($account->id, $base.$path.'return', $base.$path.'refresh');
        abort_unless(is_string($link->url) && str_starts_with($link->url, 'https://connect.stripe.com/'), 503);

        return ['url' => $link->url];
    }

    private function checkOwner(Restaurant $restaurant, Account $account): void
    {
        abort_if(! empty($account->metadata->delishio_mode) && $account->metadata->delishio_mode !== (config('services.stripe.livemode') ? 'live' : 'test'), 409, __('La cuenta Stripe pertenece a otro entorno.'));
        abort_if(($account->deleted ?? false) || (! empty($account->metadata->delishio_restaurant_id)
            && $account->metadata->delishio_restaurant_id !== (string) $restaurant->id), 409, __('La cuenta Stripe no corresponde al restaurante.'));
    }
}
