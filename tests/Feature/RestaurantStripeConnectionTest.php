<?php

use App\Models\Employee;
use App\Models\Restaurant;
use App\Models\User;
use App\Services\StripeConnectGateway;
use App\Support\RestaurantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Stripe\V2\Core\Account;
use Stripe\V2\Core\AccountLink;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function stripeRestaurant(): array
{
    $super = User::factory()->create(['user_type' => 'super_admin']);
    $restaurant = Restaurant::create(['name' => 'Restaurant A', 'created_by_user_id' => $super->id]);
    $admin = app(RestaurantContext::class)->run($restaurant, fn () => Employee::factory()->create(['role' => 'admin']))->user;

    return [$restaurant, $admin, $super->refresh()];
}
function connectedStripeAccount(Restaurant $restaurant, bool $ready = false): Account
{
    return Account::constructFrom(['object' => 'v2.core.account', 'id' => 'acct_restaurant'.$restaurant->id, 'identity' => ['country' => 'US'],
        'configuration' => ['merchant' => ['capabilities' => ['card_payments' => ['status' => $ready ? 'active' : 'pending'], 'stripe_balance' => ['payouts' => ['status' => $ready ? 'active' : 'pending']]]]],
        'dashboard' => 'full', 'metadata' => ['delishio_restaurant_id' => (string) $restaurant->id, 'delishio_mode' => 'test']]);
}
function configuredStripe(): void
{
    config(['services.stripe.secret' => 'sk_test_local', 'services.stripe.publishable_key' => 'pk_test_local', 'services.stripe.webhook_secret' => 'whsec_local', 'services.stripe.livemode' => false, 'services.stripe.frontend_url' => 'http://localhost:4200']);
}

test('an administrator configures only their own restaurant and repeat attempts reuse the account', function () {
    [$restaurant,$admin] = stripeRestaurant();
    [$other] = stripeRestaurant();
    configuredStripe();
    $account = connectedStripeAccount($restaurant);
    $gateway = Mockery::mock(StripeConnectGateway::class)->makePartial();
    $gateway->shouldReceive('provisionAccount')->once()->withArgs(fn ($target, $country) => $target->id === $restaurant->id && $country === 'US')->andReturn($account);
    $gateway->shouldReceive('retrieveAccount')->with($account->id)->andReturn($account);
    $gateway->shouldReceive('onboardingLink')->twice()->with($account->id, 'http://localhost:4200/admin/settings?stripe=return', 'http://localhost:4200/admin/settings?stripe=refresh')->andReturn(AccountLink::constructFrom(['url' => 'https://connect.stripe.com/setup/test']));
    $this->app->instance(StripeConnectGateway::class, $gateway);
    $this->actingAs($admin, 'sanctum');
    $this->postJson('/api/v1/admin/stripe-connect/onboarding', ['country' => 'US'])->assertOk()->assertJsonPath('url', 'https://connect.stripe.com/setup/test')->assertHeader('Cache-Control', 'no-store, private');
    $this->postJson('/api/v1/admin/stripe-connect/onboarding')->assertOk();
    expect($restaurant->refresh()->stripe_account_id)->toBe($account->id);
    expect($other->refresh()->stripe_account_id)->toBeNull();
    $this->getJson('/api/v1/admin/stripe-connect?restaurant_id='.$other->id)->assertOk()->assertJsonPath('data.account_id', $account->id)->assertJsonPath('data.ready', false);
    $this->postJson('/api/v1/admin/stripe-connect/onboarding', ['restaurant_id' => $other->id])->assertUnprocessable();
    $this->getJson('/api/v1/auth/super-admin/restaurants/'.$other->id.'/stripe-connect')->assertForbidden();
});

test('super administrators can configure a selected restaurant without entering an account ID', function () {
    [$restaurant,,$super] = stripeRestaurant();
    configuredStripe();
    $account = connectedStripeAccount($restaurant, true);
    $gateway = Mockery::mock(StripeConnectGateway::class)->makePartial();
    $gateway->shouldReceive('provisionAccount')->once()->andReturn($account);
    $gateway->shouldReceive('retrieveAccount')->andReturn($account);
    $gateway->shouldReceive('onboardingLink')->with($account->id, 'http://localhost:4200/super-admin?stripe_restaurant='.$restaurant->id.'&stripe=return', 'http://localhost:4200/super-admin?stripe_restaurant='.$restaurant->id.'&stripe=refresh')->andReturn(AccountLink::constructFrom(['url' => 'https://connect.stripe.com/setup/test']));
    $this->app->instance(StripeConnectGateway::class, $gateway);
    $this->actingAs($super, 'sanctum')->postJson('/api/v1/auth/super-admin/restaurants/'.$restaurant->id.'/stripe-connect/onboarding', ['country' => 'US'])->assertOk();
    $this->getJson('/api/v1/auth/super-admin/restaurants/'.$restaurant->id.'/stripe-connect')->assertOk()->assertJsonPath('data.ready', true)->assertJsonPath('data.dashboard_url', 'https://dashboard.stripe.com/');
    $this->putJson('/api/v1/auth/super-admin/restaurants/'.$restaurant->id, ['stripe_account_id' => 'acct_foreign'])->assertUnprocessable()->assertJsonValidationErrors('stripe_account_id');
});

test('missing platform configuration is visible and cannot create connected accounts', function () {
    [$restaurant,$admin] = stripeRestaurant();
    config(['services.stripe.secret' => null]);
    $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/stripe-connect')->assertOk()->assertJsonPath('data.platform_configured', false)->assertJsonPath('data.connected', false);
    $this->postJson('/api/v1/admin/stripe-connect/onboarding', ['country' => 'US'])->assertStatus(503);
    expect($restaurant->refresh()->stripe_account_id)->toBeNull();
});

test('onboarding rejects unsupported countries and client-supplied account or redirect targets', function (array $payload) {
    [,$admin] = stripeRestaurant();
    configuredStripe();
    $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/stripe-connect/onboarding', $payload)->assertUnprocessable();
})->with([[['country' => 'XX']], [['stripe_account_id' => 'acct_other']], [['return_url' => 'https://evil.test']], [['refresh_url' => 'https://evil.test']]]);

test('onboarding cannot create another account after a link failure', function () {
    [$restaurant,$admin] = stripeRestaurant();
    configuredStripe();
    $account = connectedStripeAccount($restaurant);
    $gateway = Mockery::mock(StripeConnectGateway::class)->makePartial();
    $gateway->shouldReceive('provisionAccount')->once()->andReturn($account);
    $gateway->shouldReceive('retrieveAccount')->andReturn($account);
    $calls = 0;
    $gateway->shouldReceive('onboardingLink')->andReturnUsing(function () use (&$calls) {
        if (++$calls === 1) {
            throw new HttpException(503);
        }

        return AccountLink::constructFrom(['url' => 'https://connect.stripe.com/setup/retry']);
    });
    $this->app->instance(StripeConnectGateway::class, $gateway);
    $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/stripe-connect/onboarding', ['country' => 'MX'])->assertStatus(503);
    expect($restaurant->refresh()->stripe_account_id)->toBe($account->id);
    $this->postJson('/api/v1/admin/stripe-connect/onboarding')->assertOk()->assertJsonPath('url', 'https://connect.stripe.com/setup/retry');
});

test('an account carrying another restaurant identity cannot be used', function () {
    [$restaurant,$admin] = stripeRestaurant();
    [$other] = stripeRestaurant();
    configuredStripe();
    $restaurant->update(['stripe_account_id' => 'acct_wrong']);
    $gateway = Mockery::mock(StripeConnectGateway::class)->makePartial();
    $gateway->shouldReceive('retrieveAccount')->andReturn(connectedStripeAccount($other));
    $this->app->instance(StripeConnectGateway::class, $gateway);
    $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/stripe-connect')->assertConflict();
});

test('only permitted roles can configure Stripe', function (string $role) {
    [$restaurant] = stripeRestaurant();
    if ($role !== 'guest') {
        $user = in_array($role, ['waiter', 'chef']) ? app(RestaurantContext::class)->run($restaurant, fn () => Employee::factory()->create(['role' => $role, 'station' => $role === 'chef' ? 'bar' : null]))->user : User::factory()->create(['user_type' => $role]);
        $this->actingAs($user, 'sanctum');
    }
    $this->postJson('/api/v1/admin/stripe-connect/onboarding', ['country' => 'US'])->assertStatus($role === 'guest' ? 401 : 403);
})->with(['guest', 'customer', 'waiter', 'chef', 'super_admin']);

test('super administrator logos use the same public storage as restaurant settings', function () {
    [$restaurant,,$super] = stripeRestaurant();
    Storage::fake('public');
    $this->actingAs($super, 'sanctum');
    $url = '/api/v1/auth/super-admin/restaurants/'.$restaurant->id;
    $response = $this->post($url, ['_method' => 'PUT', 'logo' => UploadedFile::fake()->image('logo.png')], ['Accept' => 'application/json'])->assertOk();
    $files = Storage::disk('public')->allFiles('logos/'.$restaurant->id.'-restaurant-a');
    expect($files)->toHaveCount(1);
    $response->assertJsonPath('data.logo_url', Storage::disk('public')->url($files[0]));
    $this->post($url, ['_method' => 'PUT', 'logo' => UploadedFile::fake()->create('bad.png', 10, 'text/plain')], ['Accept' => 'application/json'])->assertUnprocessable();
    $this->post($url, ['_method' => 'PUT', 'logo' => UploadedFile::fake()->image('large.jpg')->size(2049)], ['Accept' => 'application/json'])->assertUnprocessable();
    expect(Storage::disk('public')->allFiles())->toHaveCount(1);
});

test('v2 readiness is false when included capability values are missing', function () {
    [$restaurant, $admin] = stripeRestaurant();
    configuredStripe();
    $restaurant->update(['stripe_account_id' => 'acct_missing']);
    $gateway = Mockery::mock(StripeConnectGateway::class)->makePartial();
    $gateway->shouldReceive('retrieveAccount')->andReturn(Account::constructFrom(['object' => 'v2.core.account', 'id' => 'acct_missing', 'configuration' => null, 'identity' => null]));
    $this->app->instance(StripeConnectGateway::class, $gateway);
    $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/stripe-connect')->assertOk()
        ->assertJsonPath('data.ready', false)->assertJsonPath('data.charges_enabled', false)->assertJsonPath('data.payouts_enabled', false);
});
