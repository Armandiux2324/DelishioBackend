<?php

use App\Models\Employee;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemReturn;
use App\Models\Restaurant;
use App\Models\User;
use App\Support\RestaurantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 11, 9)->startOfDay());
    $creator = User::factory()->create(['user_type' => 'super_admin']);
    $this->admins = collect(['A', 'B'])->map(function (string $name) use ($creator) {
        $restaurant = Restaurant::create(['name' => $name, 'created_by_user_id' => $creator->id,
            'currency' => 'MXN', 'timezone' => 'America/Mexico_City']);
        $user = app(RestaurantContext::class)->run($restaurant, fn () => Employee::factory()->create(['role' => 'admin']))->user;
        $user->update(['name' => 'Administradora '.$name]);

        return $user;
    });
    $this->actingAs($this->admins[0], 'sanctum');
});

function historyReturnFixture(string $name = 'Sopa de tortilla', string $reason = 'Plato frío', ?int $recorder = null): array
{
    $order = Order::factory()->create(['waiter_employee_id' => null, 'cash_register_id' => null]);
    $menu = MenuItem::factory()->create(['name' => $name]);
    $item = OrderItem::factory()->for($order)->for($menu)->create(['quantity' => 30, 'unit_price' => '10.00', 'modifiers' => 'Sin cebolla']);
    $order->update(['status' => 'closed', 'closed_at' => '2026-11-05 12:00:00', 'subtotal' => '300.00', 'tax_total' => '30.00', 'total' => '330.00']);
    $return = OrderItemReturn::factory()->for($item, 'item')->create(['recorded_by_employee_id' => $recorder ?? auth('sanctum')->id(),
        'reason' => $reason, 'amount' => '9.50', 'tax_amount' => '0.50', 'returned_at' => '2026-11-06 18:00:00']);

    return [$return, $order, $menu, $item];
}

test('history exposes readable item and recorder names with money strings and restaurant context', function () {
    [$return, $order, $menu] = historyReturnFixture();
    $this->getJson('/api/v1/admin/order-item-returns')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $return->id)->assertJsonPath('data.0.order_id', $order->id)
        ->assertJsonPath('data.0.menu_item_name', $menu->name)->assertJsonPath('data.0.modifiers', 'Sin cebolla')
        ->assertJsonPath('data.0.recorded_by_name', 'Administradora A')->assertJsonPath('data.0.quantity', 1)
        ->assertJsonPath('data.0.amount', '9.50')->assertJsonPath('data.0.tax_amount', '0.50')
        ->assertJsonPath('data.0.source', 'pos')->assertJsonPath('currency', 'MXN')
        ->assertJsonPath('timezone', 'America/Mexico_City')->assertJsonPath('meta.total', 1)
        ->assertJsonMissingPath('data.0.request_key')->assertJsonMissingPath('data.0.recordedBy')
        ->assertJsonMissingPath('data.0.pin');
});

test('history and every search stay isolated to the current restaurant', function () {
    [$local] = historyReturnFixture();
    $this->actingAs($this->admins[1], 'sanctum');
    [$foreign, $foreignOrder] = historyReturnFixture('Producto secreto B', 'Motivo privado B');
    $this->actingAs($this->admins[0], 'sanctum');
    $this->getJson('/api/v1/admin/order-item-returns')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $local->id);
    foreach (['Producto secreto B', 'Motivo privado B', 'Administradora B', '#'.$foreign->id, '#'.$foreignOrder->id] as $search) {
        $this->getJson('/api/v1/admin/order-item-returns?'.http_build_query(['search' => $search]))->assertOk()->assertJsonCount(0, 'data');
    }
});

test('search finds return identifiers order numbers products reasons and the recorder', function () {
    [$return, $order] = historyReturnFixture();
    foreach ([(string) $return->id, '#'.$order->id, 'tortilla', 'frío', 'Administradora A'] as $search) {
        $this->getJson('/api/v1/admin/order-item-returns?'.http_build_query(['search' => $search]))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $return->id);
    }
    $this->getJson('/api/v1/admin/order-item-returns?search=inexistente')->assertOk()->assertJsonCount(0, 'data');
});

test('history is paginated and keeps the newest registration first', function () {
    [$first, , , $item] = historyReturnFixture();
    $more = OrderItemReturn::factory()->count(20)->for($item, 'item')->create();
    $this->getJson('/api/v1/admin/order-item-returns')->assertOk()->assertJsonCount(20, 'data')
        ->assertJsonPath('data.0.id', $more->last()->id)->assertJsonPath('meta.total', 21)->assertJsonPath('meta.last_page', 2);
    $this->getJson('/api/v1/admin/order-item-returns?page=2')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first->id);
});

test('historical names remain available after a menu item and the recording user are removed', function () {
    $recorder = Employee::factory()->create(['role' => 'admin']);
    $recorder->user->update(['name' => 'Mariana Histórica']);
    [$return, , $menu] = historyReturnFixture(recorder: $recorder->user_id);
    $menu->delete();
    $recorder->user->delete();
    foreach (['tortilla', 'Mariana Histórica'] as $search) {
        $this->getJson('/api/v1/admin/order-item-returns?'.http_build_query(['search' => $search]))->assertOk()
            ->assertJsonPath('data.0.id', $return->id)->assertJsonPath('data.0.menu_item_name', 'Sopa de tortilla')
            ->assertJsonPath('data.0.recorded_by_name', 'Mariana Histórica');
    }
});

test('history validates query parameters and rejects a supplied tenant', function () {
    foreach ([['page' => 0], ['search' => ['invalid']], ['search' => str_repeat('a', 256)], ['restaurant_id' => 2]] as $query) {
        $this->getJson('/api/v1/admin/order-item-returns?'.http_build_query($query))->assertUnprocessable();
    }
});

test('only an authenticated restaurant administrator can read the history', function () {
    foreach (['waiter', 'chef'] as $role) {
        $employee = Employee::factory()->create(['role' => $role]);
        $this->actingAs($employee->user, 'sanctum')->getJson('/api/v1/admin/order-item-returns')->assertForbidden();
    }
    $this->actingAs(User::factory()->create(['user_type' => 'customer']), 'sanctum')->getJson('/api/v1/admin/order-item-returns')->assertForbidden();
});
