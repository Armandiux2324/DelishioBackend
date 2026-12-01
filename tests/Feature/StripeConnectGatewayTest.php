<?php

use App\Models\AdvanceOrderPayment;
use App\Models\Restaurant;
use App\Services\StripeConnectGateway;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;
use Stripe\V2\Core\Account;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

class CustomerApiStripeTransport implements ClientInterface
{
    public array $calls = [];

    public array $responses = [];

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null): array
    {
        if (is_string($params)) {
            $params = json_decode($params, true, 512, JSON_THROW_ON_ERROR);
        }
        $this->calls[] = compact('method', 'absUrl', 'headers', 'params');
        $response = array_shift($this->responses);
        if ($response === null) {
            throw new RuntimeException('Unexpected Stripe HTTP request');
        }

        return [json_encode($response['body'], JSON_THROW_ON_ERROR), $response['code'] ?? 200, ['request-id' => 'req_local']];
    }
}

beforeEach(function () {
    config(['services.stripe.secret' => 'sk_test_local', 'services.stripe.livemode' => false]);
    $this->transport = new CustomerApiStripeTransport;
    ApiRequestor::setHttpClient($this->transport);
    $this->payment = new AdvanceOrderPayment(['order_id' => 42, 'stripe_account_id' => 'acct_restaurant',
        'currency' => 'USD', 'amount' => '113.30', 'request_key' => '11111111-1111-4111-8111-111111111111']);
    $this->payment->forceFill(['id' => 7]);
    $this->gateway = new StripeConnectGateway;
});

afterEach(function () {
    ApiRequestor::setHttpClient(new CurlClient);
});

test('the actual SDK sends server amount currency direct account and stable idempotency on intent creation', function () {
    $this->transport->responses = [['body' => ['object' => 'payment_intent', 'id' => 'pi_created', 'amount' => 11330]]];
    expect($this->gateway->createIntent($this->payment)->id)->toBe('pi_created');
    $call = $this->transport->calls[0];
    expect($call['method'])->toBe('post')->and($call['absUrl'])->toBe('https://api.stripe.com/v1/payment_intents')
        ->and($call['params']['amount'])->toBe(11330)->and($call['params']['currency'])->toBe('usd')
        ->and($call['params'])->not->toHaveKey('payment_method_types')
        ->and($call['params']['capture_method'])->toBe('manual')
        ->and($call['params']['metadata']['delishio_order_id'])->toBe('42')
        ->and(implode("\n", $call['headers']))->toContain('Stripe-Account: acct_restaurant')
        ->toContain('Idempotency-Key: delishio-intent-dynamic-11111111-1111-4111-8111-111111111111');
});

test('capture and void use the original connected account and stable operation keys', function (string $operation, string $status, string $endpoint) {
    $this->payment->payment_intent_id = 'pi_existing';
    $this->transport->responses = [
        ['body' => ['object' => 'payment_intent', 'id' => 'pi_existing', 'status' => 'requires_capture']],
        ['body' => ['object' => 'payment_intent', 'id' => 'pi_existing', 'status' => $status]],
    ];
    expect($this->gateway->{$operation.'Intent'}($this->payment)->status)->toBe($status);
    $call = $this->transport->calls[1];
    expect($call['method'])->toBe('post')->and($call['absUrl'])->toBe('https://api.stripe.com/v1/payment_intents/pi_existing/'.$endpoint)
        ->and(implode("\n", $call['headers']))->toContain('Stripe-Account: acct_restaurant')
        ->toContain('Idempotency-Key: delishio-'.$operation.'-'.$this->payment->request_key);
})->with([['capture', 'succeeded', 'capture'], ['void', 'canceled', 'cancel']]);

test('captured intents are recovered without another capture or cancellation', function (string $operation) {
    $this->payment->payment_intent_id = 'pi_existing';
    $this->transport->responses = [['body' => ['object' => 'payment_intent', 'id' => 'pi_existing', 'status' => 'succeeded']]];
    expect($this->gateway->{$operation.'Intent'}($this->payment)->status)->toBe('succeeded')->and($this->transport->calls)->toHaveCount(1);
})->with(['capture', 'void']);

test('a definitively failed refund gets a new idempotency key after checking for recovery', function () {
    $this->payment->payment_intent_id = 'pi_existing';
    $this->payment->refund_reference = 're_failed';
    $this->transport->responses = [
        ['body' => ['object' => 'refund', 'id' => 're_failed', 'status' => 'failed']],
        ['body' => ['object' => 'list', 'has_more' => false, 'data' => [], 'url' => '/v1/refunds']],
        ['body' => ['object' => 'refund', 'id' => 're_retry', 'status' => 'pending']],
    ];
    expect($this->gateway->refund($this->payment)->id)->toBe('re_retry');
    expect(implode("\n", $this->transport->calls[2]['headers']))
        ->toContain('Idempotency-Key: delishio-refund-'.$this->payment->request_key.'-re_failed');
});

test('the SDK retrieves an existing intent on its captured account', function () {
    $this->payment->payment_intent_id = 'pi_existing';
    $this->transport->responses = [['body' => ['object' => 'payment_intent', 'id' => 'pi_existing']]];
    expect($this->gateway->retrieveIntent($this->payment)->id)->toBe('pi_existing');
    $call = $this->transport->calls[0];
    expect($call['method'])->toBe('get')->and($call['absUrl'])->toBe('https://api.stripe.com/v1/payment_intents/pi_existing')
        ->and(implode("\n", $call['headers']))->toContain('Stripe-Account: acct_restaurant');
});

test('refund uses the same account searches for recovery first and requests the full remaining amount', function () {
    $this->payment->payment_intent_id = 'pi_paid';
    $this->transport->responses = [
        ['body' => ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/refunds']],
        ['body' => ['object' => 'refund', 'id' => 're_created', 'status' => 'succeeded']],
    ];
    expect($this->gateway->refund($this->payment)->id)->toBe('re_created');
    expect($this->transport->calls)->toHaveCount(2);
    $list = $this->transport->calls[0];
    $create = $this->transport->calls[1];
    expect($list['params']['payment_intent'])->toBe('pi_paid')->and($create['method'])->toBe('post')
        ->and($create['params'])->not->toHaveKey('amount')->and($create['params']['payment_intent'])->toBe('pi_paid')
        ->and($create['params']['metadata']['delishio_payment_id'])->toBe('7')
        ->and(implode("\n", $create['headers']))->toContain('Stripe-Account: acct_restaurant')
        ->toContain('Idempotency-Key: delishio-refund-11111111-1111-4111-8111-111111111111-initial');
});

test('a refund recovered from Stripe does not create another refund after a lost local response', function () {
    $this->payment->payment_intent_id = 'pi_paid';
    $this->transport->responses = [['body' => ['object' => 'list', 'has_more' => false, 'url' => '/v1/refunds',
        'data' => [['object' => 'refund', 'id' => 're_found', 'amount' => 11330, 'status' => 'pending', 'metadata' => []]]]]];
    expect($this->gateway->refund($this->payment)->id)->toBe('re_found')->and($this->transport->calls)->toHaveCount(1);
});

test('saved refund references are polled instead of being created again', function () {
    $this->payment->refund_reference = 're_saved';
    $this->transport->responses = [['body' => ['object' => 'refund', 'id' => 're_saved', 'status' => 'succeeded']]];
    expect($this->gateway->refund($this->payment)->status)->toBe('succeeded')->and($this->transport->calls)->toHaveCount(1);
    expect($this->transport->calls[0]['absUrl'])->toBe('https://api.stripe.com/v1/refunds/re_saved');
});

test('already fully refunded external partial refunds do not cause another API refund', function () {
    $this->payment->payment_intent_id = 'pi_paid';
    $this->transport->responses = [['body' => ['object' => 'list', 'has_more' => false, 'url' => '/v1/refunds',
        'data' => [
            ['object' => 'refund', 'id' => 're_part_1', 'amount' => 4000, 'status' => 'succeeded', 'metadata' => []],
            ['object' => 'refund', 'id' => 're_part_2', 'amount' => 7330, 'status' => 'succeeded', 'metadata' => []],
        ]]]];
    expect($this->gateway->refund($this->payment)->status)->toBe('succeeded')->and($this->transport->calls)->toHaveCount(1);
});

test('gateway failures do not expose provider diagnostics', function () {
    $this->transport->responses = [['code' => 400, 'body' => ['error' => ['type' => 'invalid_request_error',
        'code' => 'account_invalid', 'message' => 'Private provider diagnostic']]]];
    try {
        $this->gateway->createIntent($this->payment);
        $this->fail('The SDK error should not be returned');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(503)->and($exception->getMessage())->not->toContain('Private provider diagnostic');
    }
});

test('missing credentials stop before any SDK HTTP request', function () {
    config(['services.stripe.secret' => null]);
    expect(fn () => $this->gateway->createIntent($this->payment))->toThrow(HttpException::class);
    expect($this->transport->calls)->toBe([]);
});

test('test environments cannot accidentally submit requests with a live secret', function () {
    config(['services.stripe.secret' => 'sk_live_placeholder']);
    expect(fn () => $this->gateway->createIntent($this->payment))->toThrow(HttpException::class);
    expect($this->transport->calls)->toBe([]);
});

test('account provisioning uses the existing SDK with Stripe-managed requirements and account-paid fees', function () {
    $restaurant = new Restaurant(['name' => 'Test']);
    $restaurant->forceFill(['id' => 42]);
    $this->transport->responses = [['body' => ['next_page_url' => null, 'data' => [], 'has_more' => false]], ['body' => ['object' => 'v2.core.account', 'id' => 'acct_new']]];
    expect($this->gateway->provisionAccount($restaurant, 'MX')->id)->toBe('acct_new');
    $call = $this->transport->calls[1];
    expect($call['absUrl'])->toBe('https://api.stripe.com/v2/core/accounts');
    expect($this->transport->calls[0]['params']['limit'])->toBe(20);
    expect($call['params']['identity']['country'])->toBe('MX');
    expect($call['params']['dashboard'])->toBe('full');
    expect($call['params']['defaults']['responsibilities'])->toBe(['fees_collector' => 'stripe', 'losses_collector' => 'stripe']);
    expect($call['params']['metadata'])->toBe(['delishio_restaurant_id' => '42', 'delishio_mode' => 'test', 'delishio_signature' => hash_hmac('sha256', '42:test', (string) config('app.key'))]);
    expect(implode("\n", $call['headers']))->toContain('Idempotency-Key: delishio-account-v2-42-test-MX');
});
test('account provisioning recovers an earlier account instead of creating another after a lost response', function () {
    $restaurant = new Restaurant(['name' => 'Test']);
    $restaurant->forceFill(['id' => 42]);
    $this->transport->responses = [['body' => ['next_page_url' => null, 'has_more' => false, 'data' => [['object' => 'v2.core.account', 'id' => 'acct_other', 'metadata' => ['delishio_restaurant_id' => '99', 'delishio_mode' => 'test']], ['object' => 'v2.core.account', 'id' => 'acct_recovered', 'metadata' => ['delishio_restaurant_id' => '42', 'delishio_mode' => 'test', 'delishio_signature' => hash_hmac('sha256', '42:test', (string) config('app.key'))]]]]]];
    expect($this->gateway->provisionAccount($restaurant, 'US')->id)->toBe('acct_recovered');
    expect($this->transport->calls)->toHaveCount(1);
});
test('onboarding links point to the correct return and refresh pages', function () {
    $this->transport->responses = [['body' => ['object' => 'v2.core.account_link', 'url' => 'https://connect.stripe.com/setup/test']]];
    $this->gateway->onboardingLink('acct_restaurant', 'https://delishio.com/admin/settings?stripe=return', 'https://delishio.com/admin/settings?stripe=refresh');
    expect($this->transport->calls[0]['params'])->toBe(['account' => 'acct_restaurant', 'use_case' => ['type' => 'account_onboarding', 'account_onboarding' => ['return_url' => 'https://delishio.com/admin/settings?stripe=return', 'refresh_url' => 'https://delishio.com/admin/settings?stripe=refresh', 'collection_options' => ['fields' => 'eventually_due']]]]);
});
test('online payments require both charges and payouts and an active card capability', function (bool $charges, bool $payouts, string $capability) {
    config(['services.stripe.publishable_key' => 'pk_test_local', 'services.stripe.webhook_secret' => 'whsec_local']);
    $this->transport->responses = [['body' => ['object' => 'v2.core.account', 'id' => 'acct_restaurant', 'configuration' => ['merchant' => ['capabilities' => ['card_payments' => ['status' => $charges ? $capability : 'inactive'], 'stripe_balance' => ['payouts' => ['status' => $payouts ? 'active' : 'inactive']]]]]]]];
    expect(fn () => $this->gateway->assertReady('acct_restaurant', 42))->toThrow(HttpException::class);
})->with([[false, true, 'active'], [true, false, 'active'], [true, true, 'pending']]);

test('unsigned Stripe metadata cannot redirect another restaurant to an existing account', function () {
    $restaurant = new Restaurant(['name' => 'Target']);
    $restaurant->forceFill(['id' => 42]);
    $this->transport->responses = [['body' => ['next_page_url' => null, 'has_more' => false, 'data' => [['object' => 'v2.core.account', 'id' => 'acct_attacker', 'metadata' => ['delishio_restaurant_id' => '42', 'delishio_mode' => 'test', 'delishio_signature' => 'forged']]]]], ['body' => ['object' => 'v2.core.account', 'id' => 'acct_safe']]];
    expect($this->gateway->provisionAccount($restaurant, 'US')->id)->toBe('acct_safe');
    expect($this->transport->calls)->toHaveCount(2);
});

test('account retrieval uses v2 includes and keeps the existing account identifier', function () {
    $this->transport->responses = [['body' => ['object' => 'v2.core.account', 'id' => 'acct_legacy', 'configuration' => null, 'identity' => null]]];
    $account = $this->gateway->retrieveAccount('acct_legacy');
    expect($account)->toBeInstanceOf(Account::class)->and($account->id)->toBe('acct_legacy');
    expect($this->transport->calls[0]['absUrl'])->toBe('https://api.stripe.com/v2/core/accounts/acct_legacy');
    expect($this->transport->calls[0]['params']['include'])->toBe(['configuration.merchant', 'identity', 'requirements']);
});

test('v2 recovery follows pagination instead of creating a duplicate account', function () {
    $restaurant = new Restaurant(['name' => 'Recovered']);
    $restaurant->forceFill(['id' => 42]);
    $this->transport->responses = [
        ['body' => ['data' => [], 'next_page_url' => '/v2/core/accounts?page=second']],
        ['body' => ['next_page_url' => null, 'data' => [['object' => 'v2.core.account', 'id' => 'acct_found', 'metadata' => ['delishio_restaurant_id' => '42', 'delishio_mode' => 'test', 'delishio_signature' => hash_hmac('sha256', '42:test', (string) config('app.key'))]]]]],
    ];
    expect($this->gateway->provisionAccount($restaurant, 'MX')->id)->toBe('acct_found');
    expect($this->transport->calls)->toHaveCount(2);
    expect($this->transport->calls[1]['method'])->toBe('get');
});

test('closed v2 accounts cannot accept online payments even with active capabilities', function () {
    config(['services.stripe.publishable_key' => 'pk_test_local', 'services.stripe.webhook_secret' => 'whsec_local']);
    $this->transport->responses = [['body' => ['object' => 'v2.core.account', 'id' => 'acct_closed', 'closed' => true,
        'configuration' => ['merchant' => ['capabilities' => ['card_payments' => ['status' => 'active'], 'stripe_balance' => ['payouts' => ['status' => 'active']]]]]]]];
    expect(fn () => $this->gateway->assertReady('acct_closed', 42))->toThrow(HttpException::class);
});

test('Stripe setup errors give safe actionable messages', function (int $status, string $code, string $expected) {
    app()->setLocale('es');
    $this->transport->responses = [['code' => $status, 'body' => ['error' => ['type' => 'invalid_request_error', 'code' => $code, 'message' => 'Private provider diagnostic']]]];
    try {
        $this->gateway->retrieveAccount('acct_example');
        $this->fail('Stripe error was not handled');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(503);
        expect($exception->getMessage())->toContain($expected)->not->toContain('Private provider diagnostic');
    }
})->with([[403, 'permission_denied', 'permisos'], [400, 'connect_profile_not_submitted', 'configuración de Connect'], [400, 'cross_border_connected_account_creation_not_allowed', 'combinación de país']]);
