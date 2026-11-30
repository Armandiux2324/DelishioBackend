<?php

use App\Mail\SendVerificationCode;
use App\Models\Customer;
use App\Models\User;
use App\Models\VerificationCode;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function googleTestKeys(): array
{
    static $keys;
    if (! $keys) {
        $config = tempnam(sys_get_temp_dir(), 'google-jwt-');
        file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n");
        try {
            $key = openssl_pkey_new(['config' => $config, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, $private, null, ['config' => $config]);
        } finally {
            unlink($config);
        }
        $rsa = openssl_pkey_get_details($key)['rsa'];
        $keys = [$private, ['keys' => [['kid' => 'test-key', 'kty' => 'RSA', 'alg' => 'RS256', 'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e'])]]]];
    }

    return $keys;
}

function googleTestCredential(array $changes = []): array
{
    Http::fake(['www.googleapis.com/oauth2/v3/certs' => Http::response(googleTestKeys()[1], 200, ['Cache-Control' => 'public, max-age=3600'])]);
    $nonce = test()->postJson('/api/v1/auth/google/challenge')->assertOk()->json('nonce');
    $claims = array_replace(['iss' => 'https://accounts.google.com', 'aud' => config('services.google.client_id'),
        'sub' => '123456789012345678901', 'email' => 'client@gmail.com', 'email_verified' => true,
        'iat' => time(), 'exp' => time() + 3600, 'nonce' => $nonce, 'name' => 'Google Customer'], $changes);

    return ['nonce' => $nonce, 'credential' => JWT::encode($claims, googleTestKeys()[0], 'RS256', 'test-key')];
}

function googlePending(array $changes = []): array
{
    return test()->postJson('/api/v1/auth/google', googleTestCredential($changes))->assertOk()->json();
}

function googleRegistration(array $pending): array
{
    return ['ticket' => $pending['ticket'], 'name' => 'Client', 'username' => 'google_client', 'phone' => '5551234567', 'locale' => 'es',
        'password' => 'Password123!', 'password_confirmation' => 'Password123!'];
}

test('Google creates a customer with a normal password, verified email and QR without changing normal login', function () {
    Mail::fake();
    $pending = googlePending();
    expect($pending['google_action'])->toBe('register');
    $response = $this->postJson('/api/v1/auth/google/complete', googleRegistration($pending))->assertOk()
        ->assertJsonPath('user.user_type', 'customer')->assertJsonPath('user.email', 'client@gmail.com')->assertJsonMissingPath('user.google_subject')->assertJsonMissingPath('user.password');
    $user = User::where('email', 'client@gmail.com')->firstOrFail();
    expect($user->google_subject)->toBe('123456789012345678901');
    expect($user->customer->qr_code)->not->toBeEmpty();
    expect($user->customer->phone)->toBe('5551234567');
    expect(Hash::check('Password123!', $user->password))->toBeTrue();
    $this->postJson('/api/v1/auth/login', ['login' => 'google_client', 'password' => 'Password123!'])->assertOk()->assertJsonPath('user.id', $user->id);
    Mail::assertNothingSent();
    $this->postJson('/api/v1/auth/google/complete', googleRegistration($pending))->assertUnauthorized();
});

test('existing customers must confirm their password to link Google and their QR and password remain unchanged', function () {
    $customer = Customer::factory()->create(['user_id' => User::factory()->create(['user_type' => 'customer', 'email' => 'client@gmail.com'])->id]);
    $pending = googlePending();
    expect($pending['google_action'])->toBe('link');
    expect($customer->user->fresh()->google_subject)->toBeNull();
    $this->postJson('/api/v1/auth/google/complete', ['ticket' => $pending['ticket'], 'password' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('password');
    expect($customer->user->fresh()->google_subject)->toBeNull();
    $this->postJson('/api/v1/auth/google/complete', ['ticket' => $pending['ticket'], 'password' => 'password'])->assertOk()->assertJsonPath('user.id', $customer->user_id);
    expect($customer->fresh()->qr_code)->toBe($customer->qr_code);
    expect(Hash::check('password', $customer->user->fresh()->password))->toBeTrue();
    $this->postJson('/api/v1/auth/google', googleTestCredential())->assertOk()->assertJsonPath('user.id', $customer->user_id);
});

test('Google keeps enabled two factor authentication before issuing a session', function () {
    Mail::fake();
    $user = User::factory()->create(['user_type' => 'customer', 'email' => 'client@gmail.com', 'two_factor_enabled' => true]);
    Customer::factory()->create(['user_id' => $user->id]);
    $user->forceFill(['google_subject' => '123456789012345678901'])->save();
    $challenge = $this->postJson('/api/v1/auth/google', googleTestCredential())->assertOk()->assertJsonPath('requires_2fa', true)->assertJsonMissingPath('access_token')->json();
    expect($user->tokens()->count())->toBe(0);
    Mail::assertQueued(SendVerificationCode::class);
    $code = VerificationCode::where('user_id', $user->id)->where('type', 'login_2fa')->latest('id')->firstOrFail();
    $this->postJson('/api/v1/auth/login/verify-2fa', ['ticket' => $challenge['ticket'], 'code' => $code->code])->assertOk()->assertJsonPath('user.id', $user->id);
});

test('employees, super administrators and inactive or deleted customers cannot sign in with Google', function (string $kind) {
    $user = User::factory()->create(['user_type' => in_array($kind, ['employee', 'super_admin']) ? $kind : 'customer', 'email' => 'client@gmail.com']);
    if ($user->user_type === 'customer') {
        Customer::factory()->create(['user_id' => $user->id]);
    }
    if ($kind === 'inactive') {
        $user->forceFill(['active' => false])->save();
    }
    if ($kind === 'deleted') {
        $user->delete();
    }
    $this->postJson('/api/v1/auth/google', googleTestCredential())->assertForbidden();
    expect($user->tokens()->count())->toBe(0);
})->with(['employee', 'super_admin', 'inactive', 'deleted']);

test('invalid Google claims are rejected without creating an account', function (array $changes) {
    $this->postJson('/api/v1/auth/google', googleTestCredential($changes))->assertUnauthorized();
    expect(User::count())->toBe(0);
})->with([
    [['aud' => 'another-client']], [['azp' => 'another-client']], [['iss' => 'https://evil.test']],
    [['exp' => 1]], [['iat' => time() + 3600]], [['nonce' => 'wrong']], [['email_verified' => false]],
    [['sub' => '']], [['exp' => null]], [['email' => 'invalid']],
]);

test('tampered signatures and algorithm confusion are rejected', function (string $kind) {
    $data = googleTestCredential();
    if ($kind === 'signature') {
        $parts = explode('.', $data['credential']);
        $parts[2] = JWT::urlsafeB64Encode(str_repeat('x', 256));
        $data['credential'] = implode('.', $parts);
    } else {
        $data['credential'] = JWT::encode(['nonce' => $data['nonce']], str_repeat('secret', 12), 'HS256', 'test-key');
    }
    $this->postJson('/api/v1/auth/google', $data)->assertUnauthorized();
})->with(['signature', 'algorithm']);

test('nonce and pending registration expire and cannot be reused', function () {
    $data = googleTestCredential();
    $this->postJson('/api/v1/auth/google', $data)->assertOk();
    $this->postJson('/api/v1/auth/google', $data)->assertUnauthorized();
    $pending = googlePending();
    $other = googleTestCredential();
    $this->travel(6)->minutes();
    $this->postJson('/api/v1/auth/google', $other)->assertUnauthorized();
    $this->postJson('/api/v1/auth/google/complete', googleRegistration($pending))->assertUnauthorized();
});

test('registration preserves phone, password confirmation and role validation', function (array $changes, string $field) {
    $pending = googlePending();
    $this->postJson('/api/v1/auth/google/complete', array_replace(googleRegistration($pending), $changes))->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(User::count())->toBe(0);
})->with([[['phone' => ''], 'phone'], [['password_confirmation' => 'wrong'], 'password'], [['user_type' => 'super_admin'], 'user_type'], [['email' => 'other@gmail.com'], 'email']]);

test('third party Google emails retain email verification instead of treating Google as email authority', function () {
    Mail::fake();
    $pending = googlePending(['email' => 'client@example.test']);
    $this->postJson('/api/v1/auth/google/complete', googleRegistration($pending))->assertOk()->assertJsonPath('verification_required', true)->assertJsonMissingPath('access_token');
    expect(User::sole()->email_verified_at)->toBeNull();
    expect(User::sole()->tokens()->count())->toBe(0);
    Mail::assertQueued(SendVerificationCode::class);
});

test('Google failures do not disable password sign in', function () {
    Http::fake(['*' => Http::response([], 503)]);
    $nonce = $this->postJson('/api/v1/auth/google/challenge')->json('nonce');
    $this->postJson('/api/v1/auth/google', ['nonce' => $nonce, 'credential' => 'invalid'])->assertStatus(503);
    $user = User::factory()->create(['user_type' => 'customer']);
    Customer::factory()->create(['user_id' => $user->id]);
    $this->postJson('/api/v1/auth/login', ['login' => $user->email, 'password' => 'password'])->assertOk();
});

test('an unknown key ID refreshes cached Google keys during rotation', function () {
    $data = googleTestCredential();
    $old = googleTestKeys()[1];
    $old['keys'][0]['kid'] = 'retired-key';
    Cache::put('google-sign-in:jwks', $old, 3600);
    $this->postJson('/api/v1/auth/google', $data)->assertOk()->assertJsonPath('google_action', 'register');
    Http::assertSentCount(1);
});

test('password linking attempts are limited across new Google tickets', function (string $cacheStore) {
    config(['cache.default' => $cacheStore]);
    $user = User::factory()->create(['user_type' => 'customer', 'email' => 'client@gmail.com']);
    Customer::factory()->create(['user_id' => $user->id]);
    $pending = googlePending();
    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/v1/auth/google/complete', ['ticket' => $pending['ticket'], 'password' => 'wrong'])->assertUnprocessable();
    }
    $fresh = googlePending();
    $this->postJson('/api/v1/auth/google/complete', ['ticket' => $fresh['ticket'], 'password' => 'password'])->assertTooManyRequests();
    expect($user->fresh()->google_subject)->toBeNull();
    expect($user->tokens()->count())->toBe(0);
})->with(['array', 'database']);

test('a missing client ID disables Google without contacting its servers', function () {
    config(['services.google.client_id' => '']);
    Http::fake();
    $this->postJson('/api/v1/auth/google/challenge')->assertStatus(503);
    Http::assertNothingSent();
});
