<?php

use App\Models\Customer;
use App\Models\Employee;
use App\Models\LoyaltyBalance;
use App\Models\Restaurant;
use App\Models\User;
use App\Support\RestaurantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);
beforeEach(function () {
    $this->restaurant = Restaurant::create(['name' => 'Delishio Norte', 'created_by_user_id' => User::factory()->create(['user_type' => 'super_admin'])->id]);
    $this->admin = app(RestaurantContext::class)->run($this->restaurant, fn () => Employee::factory()->create(['role' => 'admin']))->user;
    $this->actingAs($this->admin, 'sanctum');
});
test('logo is stored on the public disk with its tenant URL', function () {
    Storage::fake('public');
    $response = $this->post('/api/v1/admin/restaurant/configuration', ['_method' => 'PATCH', 'logo' => UploadedFile::fake()->image('logo.png'), 'schedule' => '09:00 - 23:00'], ['Accept' => 'application/json'])->assertOk();
    $files = Storage::disk('public')->allFiles('logos/'.$this->restaurant->id.'-delishio-norte');
    expect($files)->toHaveCount(1);
    $response->assertJsonPath('data.logo_url', Storage::disk('public')->url($files[0]))->assertJsonPath('data.schedule', '09:00 - 23:00');
    expect($this->restaurant->refresh()->logo_url)->toBe(Storage::disk('public')->url($files[0]));
});
test('invalid logos and invalid final configuration never write files', function () {
    Storage::fake('public');
    foreach ([UploadedFile::fake()->create('bad.png', 10, 'text/plain'), UploadedFile::fake()->image('big.jpg')->size(2049)] as $file) {
        $this->post('/api/v1/admin/restaurant/configuration', ['_method' => 'PATCH', 'logo' => $file], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('logo');
    }
    $this->post('/api/v1/admin/restaurant/configuration', ['_method' => 'PATCH', 'logo' => UploadedFile::fake()->image('valid.jpg'), 'loyalty_enabled' => 1, 'loyalty_factor' => 10, 'loyalty_redeem_value' => 5], ['Accept' => 'application/json'])->assertUnprocessable();
    expect(Storage::disk('public')->allFiles())->toBeEmpty();
});
test('independent earning and redemption values survive disabling loyalty', function () {
    $this->patchJson('/api/v1/admin/restaurant/configuration', ['loyalty_enabled' => true, 'loyalty_factor' => '0.1', 'loyalty_redeem_value' => '10'])->assertOk()->assertJsonPath('data.loyalty_factor', '0.1000')->assertJsonPath('data.loyalty_redeem_value', '10.0000');
    $this->patchJson('/api/v1/admin/restaurant/configuration', ['loyalty_enabled' => false, 'loyalty_factor' => null, 'loyalty_redeem_value' => null])->assertOk()->assertJsonPath('data.loyalty_factor', '0.1000')->assertJsonPath('data.loyalty_redeem_value', '10.0000');
    $this->patchJson('/api/v1/admin/restaurant/configuration', ['loyalty_enabled' => true])->assertOk();
    $this->patchJson('/api/v1/admin/restaurant/configuration', ['loyalty_factor' => 10])->assertUnprocessable()->assertJsonValidationErrors('loyalty_factor');
});
test('employee self exclusion is opt in and paginated correctly', function () {
    $other = Employee::factory()->create(['role' => 'chef', 'station' => 'kitchen']);
    $this->getJson('/api/v1/admin/employees?exclude_self=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.user_id', $other->user_id)->assertJsonPath('meta.total', 1);
    $this->getJson('/api/v1/admin/employees')->assertOk()->assertJsonCount(2, 'data');
});
test('migration refuses fractional legacy points without changing data or schema', function () {
    $customer = Customer::factory()->create();
    DB::table('loyalty_balances')->insert(['customer_id' => $customer->user_id, 'restaurant_id' => $this->restaurant->id, 'points_balance' => '1.5']);
    $before = Schema::getColumnType('loyalty_balances', 'points_balance');
    $migration = require glob(database_path('migrations/*_convert_loyalty_points_to_bigints.php'))[0];
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'fractional points');
    expect((string) DB::table('loyalty_balances')->value('points_balance'))->toBe('1.5');
    expect(Schema::getColumnType('loyalty_balances', 'points_balance'))->toBe($before);
});
test('new fractional point balances cannot be persisted', function (string $points) {
    $customer = Customer::factory()->create();
    expect(fn () => LoyaltyBalance::create(['customer_id' => $customer->user_id, 'points_balance' => $points]))->toThrow(ValidationException::class);
})->with(['2.5', '1.0001']);

test('logos cannot target another tenant and are only written to the authenticated restaurant', function () {
    Storage::fake('public');
    $other = Restaurant::create(['name' => 'Other', 'created_by_user_id' => $this->restaurant->created_by_user_id]);
    $this->post('/api/v1/admin/restaurant/configuration', ['_method' => 'PATCH', 'restaurant_id' => $other->id, 'logo' => UploadedFile::fake()->image('logo.jpg')], ['Accept' => 'application/json'])->assertUnprocessable();
    expect(Storage::disk('public')->allFiles())->toBeEmpty();
    expect($other->refresh()->logo_url)->toBeNull();
});

test('bigint migration round trip preserves whole points and refuses fractions before any schema changes', function () {
    $customer = Customer::factory()->create();
    $balance = LoyaltyBalance::create(['customer_id' => $customer->user_id, 'points_balance' => '123.00']);
    $migration = require glob(database_path('migrations/*_convert_loyalty_points_to_bigints.php'))[0];
    $migration->down();
    $migration->up();
    expect($balance->refresh()->points_balance)->toBe('123.00');
    $migration->down();
    DB::table('loyalty_transactions')->insert(['customer_id' => $customer->user_id, 'restaurant_id' => $this->restaurant->id, 'order_id' => null, 'type' => 'earn', 'points' => '0.5', 'base_amount' => null, 'created_at' => now()]);
    $before = Schema::getColumnType('loyalty_balances', 'points_balance');
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'fractional points');
    expect(Schema::getColumnType('loyalty_balances', 'points_balance'))->toBe($before);
});
