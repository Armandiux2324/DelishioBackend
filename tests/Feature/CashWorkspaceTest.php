<?php

use App\Models\CashMovement;
use App\Models\CashRegister;
use App\Models\Category;
use App\Models\Employee;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Restaurant;
use App\Models\SuperCategory;
use App\Models\TaxClass;
use App\Models\User;
use App\Models\WorkShift;
use App\Support\RestaurantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $creator = User::factory()->create(['user_type' => 'super_admin']);
    $this->a = Restaurant::create(['name' => 'A', 'created_by_user_id' => $creator->id, 'currency' => 'USD']);
    $this->b = Restaurant::create(['name' => 'B', 'created_by_user_id' => $creator->id]);
    $this->admin = app(RestaurantContext::class)->run($this->a, fn () => Employee::factory()->create(['role' => 'admin']))->user;
    $this->waiter = app(RestaurantContext::class)->run($this->a, fn () => Employee::factory()->create(['role' => 'waiter']))->user;
    $this->foreign = app(RestaurantContext::class)->run($this->b, fn () => Employee::factory()->create(['role' => 'admin']))->user;
    $this->actingAs($this->admin, 'sanctum');
});

test('cash workspace reconciles current cash only and excludes card transfer and foreign registers', function () {
    $register = CashRegister::factory()->create(['opening_amount' => '100.10']);
    $closed = Order::factory()->create(['cash_register_id' => $register->id, 'status' => 'closed', 'closed_at' => now()]);
    $closed->payments()->create(['method' => 'cash', 'amount' => '20.25']);
    $closed->payments()->create(['method' => 'card', 'amount' => '80.00', 'surcharge_amount' => '2.40']);
    $closed->payments()->create(['method' => 'transfer', 'amount' => '5.00']);
    CashMovement::factory()->create(['cash_register_id' => $register->id, 'type' => 'cash_in', 'amount' => '10.10', 'reason' => null]);
    CashMovement::factory()->create(['cash_register_id' => $register->id, 'type' => 'cash_out', 'amount' => '2.05']);
    Order::factory()->create(['cash_register_id' => $register->id, 'status' => 'sent', 'sent_at' => now()]);
    $online = Order::factory()->create(['cash_register_id' => $register->id, 'source' => 'customer_app', 'status' => 'sent']);
    $online->advancePayment()->create(['status' => 'authorized', 'stripe_account_id' => 'acct_test', 'currency' => 'USD',
        'amount' => '10.00', 'points_to_earn' => '0', 'request_key' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64)]);
    app(RestaurantContext::class)->run($this->b, fn () => CashRegister::factory()->create(['opening_amount' => '999.00']));

    $this->getJson('/api/v1/admin/cash-workspace')->assertOk()
        ->assertJsonPath('data.currency', 'USD')->assertJsonPath('data.register.id', $register->id)
        ->assertJsonPath('data.cash_sales', '20.25')->assertJsonPath('data.cash_in', '10.10')
        ->assertJsonPath('data.cash_out', '2.05')->assertJsonPath('data.expected_cash', '128.40')
        ->assertJsonPath('data.pending_order_count', 1)->assertJsonCount(2, 'data.recent_movements')
        ->assertJsonPath('data.recent_movements.0.registered_by_employee_name', $this->admin->name);
    $online->advancePayment->update(['status' => 'captured']);
    $this->getJson('/api/v1/admin/cash-workspace')->assertOk()->assertJsonPath('data.pending_order_count', 2);
    $this->actingAs($this->foreign, 'sanctum')->getJson('/api/v1/admin/cash-workspace')
        ->assertOk()->assertJsonPath('data.expected_cash', '999.00')->assertJsonCount(0, 'data.recent_movements');
});

test('workspace without an open register never invents a balance', function () {
    CashRegister::factory()->create(['closed_at' => now(), 'expected_cash' => '500.00']);
    $this->getJson('/api/v1/admin/cash-workspace')->assertOk()->assertJsonPath('data.register', null)
        ->assertJsonPath('data.expected_cash', '0.00')->assertJsonPath('data.pending_order_count', 0);
});

test('admin prebills use checkout totals including discounts tax exemptions and delivery without changing orders', function () {
    $tax = TaxClass::factory()->create(['percentage' => '10.00']);
    $category = Category::factory()->create(['super_category_id' => SuperCategory::factory()->create(['tax_class_id' => $tax->id])->id]);
    $menu = MenuItem::factory()->create(['category_id' => $category->id, 'name' => 'Tacos']);
    $register = CashRegister::factory()->create();
    $order = Order::factory()->create(['cash_register_id' => $register->id, 'status' => 'open', 'service_type' => 'delivery', 'delivery_fee' => '5.00']);
    OrderItem::factory()->create(['order_id' => $order->id, 'menu_item_id' => $menu->id, 'quantity' => 2, 'unit_price' => '10.00']);
    OrderItem::factory()->create(['order_id' => $order->id, 'menu_item_id' => $menu->id, 'quantity' => 1, 'unit_price' => '999.00', 'cancelled' => true]);
    $shift = WorkShift::factory()->create(['employee_id' => $this->waiter->id]);
    $order->discounts()->create(['kind' => 'discount', 'amount' => '2.00', 'requested_by_employee_id' => $this->waiter->id,
        'authorized_by_employee_id' => $this->admin->id, 'work_shift_id' => $shift->id]);
    $order->update(['status' => 'sent', 'sent_at' => now()]);
    $this->getJson('/api/v1/admin/cash-prebills')->assertOk()->assertJsonPath('currency', 'USD')
        ->assertJsonCount(1, 'data')->assertJsonCount(1, 'data.0.items')
        ->assertJsonPath('data.0.subtotal', '20.00')->assertJsonPath('data.0.discount_total', '2.00')
        ->assertJsonPath('data.0.tax_total', '1.80')->assertJsonPath('data.0.total', '24.80');
    $order->taxExemptions()->create(['reason' => 'Exempt', 'requested_by_employee_id' => $this->waiter->id]);
    $this->getJson('/api/v1/admin/cash-prebills')->assertOk()->assertJsonPath('data.0.tax_total', '0.00')->assertJsonPath('data.0.total', '23.00');
    expect($order->fresh()->status)->toBe('sent')->and($order->fresh()->total)->toBe('0.00');
});

test('prebills are paginated and exclude drafts closed online orders closed registers and other restaurants', function () {
    $register = CashRegister::factory()->create();
    Order::factory()->count(21)->create(['cash_register_id' => $register->id, 'status' => 'sent', 'sent_at' => now()]);
    Order::factory()->create(['cash_register_id' => $register->id]);
    Order::factory()->create(['cash_register_id' => $register->id, 'status' => 'closed', 'closed_at' => now()]);
    Order::factory()->create(['cash_register_id' => $register->id, 'source' => 'customer_app', 'status' => 'sent', 'sent_at' => now()]);
    Order::factory()->create(['cash_register_id' => CashRegister::factory()->create(['closed_at' => now()])->id, 'status' => 'sent', 'sent_at' => now()]);
    app(RestaurantContext::class)->run($this->b, function () {
        Employee::factory()->create(['role' => 'waiter']);
        Order::factory()->create(['status' => 'sent', 'sent_at' => now()]);
    });
    $this->getJson('/api/v1/admin/cash-prebills')->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('meta.total', 21);
    $this->getJson('/api/v1/admin/cash-prebills?page=2')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/admin/cash-prebills?page=0')->assertUnprocessable();
});

test('cash workspace reads do not grant operational access to other roles', function (string $role) {
    if ($role === 'guest') {
        auth()->forgetGuards();
    } elseif ($role === 'waiter') {
        $this->actingAs($this->waiter, 'sanctum');
    } else {
        $user = $role === 'chef' ? Employee::factory()->create(['role' => 'chef', 'station' => 'kitchen'])->user : User::factory()->create(['user_type' => $role]);
        $this->actingAs($user, 'sanctum');
    }
    foreach (['cash-workspace', 'cash-prebills'] as $endpoint) {
        $this->getJson('/api/v1/admin/'.$endpoint)->assertStatus($role === 'guest' ? 401 : 403);
    }
})->with(['guest', 'waiter', 'chef', 'customer', 'super_admin']);
