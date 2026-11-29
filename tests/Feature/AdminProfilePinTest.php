<?php

use App\Models\Employee;
use App\Models\Restaurant;
use App\Models\User;
use App\Models\VerificationCode;
use App\Support\RestaurantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function profilePinAdmin(): Employee
{
    $restaurant = Restaurant::create(['name' => 'Restaurant', 'created_by_user_id' => User::factory()->create(['user_type' => 'super_admin'])->id]);

    return app(RestaurantContext::class)->run($restaurant, fn () => Employee::factory()->create(['role' => 'admin', 'pin' => '123456']));
}

function profilePinPayload(): array
{
    return ['password' => 'password', 'pin' => '004821', 'pin_confirmation' => '004821'];
}

test('administrator replaces only their own hashed PIN and revokes all sessions and unused OTPs', function () {
    $admin = profilePinAdmin();
    $other = profilePinAdmin();
    $token = $admin->user->createToken('current')->plainTextToken;
    $admin->user->createToken('other device');
    $code = VerificationCode::generate($admin->user_id, 'login_2fa');
    $this->withToken($token)->putJson('/api/v1/admin/profile/pin', profilePinPayload())
        ->assertOk()->assertExactJson(['message' => 'PIN updated. Sign in again.']);
    expect(Hash::check('004821', $admin->fresh()->pin))->toBeTrue();
    expect(Hash::check('123456', $admin->fresh()->pin))->toBeFalse();
    expect(Hash::check('123456', $other->fresh()->pin))->toBeTrue();
    expect($admin->user->tokens()->count())->toBe(0);
    expect($code->fresh()->used)->toBeTrue();
    $this->app['auth']->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/user')->assertUnauthorized();
});

test('duplicate PIN is rejected inside the restaurant but allowed across restaurants', function () {
    $admin = profilePinAdmin();
    $other = app(RestaurantContext::class)->run($admin->restaurant, fn () => Employee::factory()->create(['role' => 'admin', 'pin' => '004821']));
    $foreign = profilePinAdmin();
    $this->actingAs($admin->user, 'sanctum')->putJson('/api/v1/admin/profile/pin', profilePinPayload())
        ->assertUnprocessable()->assertJsonValidationErrors('pin');
    expect(Hash::check('123456', $admin->fresh()->pin))->toBeTrue();
    $this->actingAs($foreign->user, 'sanctum')->putJson('/api/v1/admin/profile/pin', profilePinPayload())->assertOk();
    expect(Hash::check('004821', $foreign->fresh()->pin))->toBeTrue();
    expect(Hash::check('004821', $other->fresh()->pin))->toBeTrue();
});

test('invalid input or wrong password leaves PIN and sessions intact', function (array $changes, string $field) {
    $admin = profilePinAdmin();
    $token = $admin->user->createToken('current')->plainTextToken;
    $this->withToken($token)->putJson('/api/v1/admin/profile/pin', array_replace(profilePinPayload(), $changes))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(Hash::check('123456', $admin->fresh()->pin))->toBeTrue();
    expect($admin->user->tokens()->count())->toBe(1);
})->with([
    [['password' => 'wrong'], 'password'], [['password' => ''], 'password'],
    [['pin' => '123'], 'pin'], [['pin' => '1234567'], 'pin'], [['pin' => 'abcd'], 'pin'],
    [['pin' => 4821], 'pin'], [['pin_confirmation' => '123456'], 'pin'],
    [['restaurant_id' => 999], 'restaurant_id'], [['user_id' => 999], 'user_id'], [['employee_id' => 999], 'employee_id'],
]);

test('only active restaurant administrators can change their own PIN', function (string $role) {
    if ($role !== 'guest') {
        $user = in_array($role, ['waiter', 'chef'])
            ? app(RestaurantContext::class)->run(profilePinAdmin()->restaurant, fn () => Employee::factory()->create(['role' => $role, 'station' => $role === 'chef' ? 'bar' : null]))->user
            : User::factory()->create(['user_type' => $role]);
        $this->actingAs($user, 'sanctum');
    }
    $this->putJson('/api/v1/admin/profile/pin', profilePinPayload())->assertStatus($role === 'guest' ? 401 : 403);
})->with(['guest', 'customer', 'waiter', 'chef', 'super_admin']);

test('suspended restaurants cannot reset PINs with existing sessions', function () {
    $admin = profilePinAdmin();
    $admin->restaurant->update(['status' => 'suspended']);
    $this->actingAs($admin->user, 'sanctum')->putJson('/api/v1/admin/profile/pin', profilePinPayload())->assertForbidden();
    expect(Hash::check('123456', $admin->fresh()->pin))->toBeTrue();
});

test('repeated incorrect passwords are throttled and can be retried after the cooldown', function () {
    $admin = profilePinAdmin();
    $this->actingAs($admin->user, 'sanctum');
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->putJson('/api/v1/admin/profile/pin', array_replace(profilePinPayload(), ['password' => 'wrong']))->assertUnprocessable();
    }
    $this->putJson('/api/v1/admin/profile/pin', profilePinPayload())->assertTooManyRequests();
    expect(Hash::check('123456', $admin->fresh()->pin))->toBeTrue();
    $this->travel(61)->seconds();
    $this->putJson('/api/v1/admin/profile/pin', profilePinPayload())->assertOk();
});
