<?php

use App\Models\Employee;
use App\Models\Restaurant;
use App\Models\User;
use App\Models\WorkShift;
use App\Support\RestaurantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $creator = User::factory()->create(['user_type' => 'super_admin']);
    $this->restaurantA = Restaurant::create(['name' => 'A', 'created_by_user_id' => $creator->id]);
    $this->restaurantB = Restaurant::create(['name' => 'B', 'created_by_user_id' => $creator->id]);
    foreach (['admin', 'waiter', 'chef'] as $role) {
        $this->$role = app(RestaurantContext::class)->run($this->restaurantA, fn () => Employee::factory()->create([
            'role' => $role, 'station' => $role === 'chef' ? 'kitchen' : null,
        ]))->user;
    }
    $this->other = app(RestaurantContext::class)->run($this->restaurantB, fn () => Employee::factory()->create())->user;
});

test('all employee roles clock themselves in and out using server times', function (string $role) {
    $this->travelTo(now()->startOfSecond());
    $user = $this->$role;
    $this->actingAs($user, 'sanctum');
    $id = $this->postJson('/api/v1/work-shifts')->assertCreated()->assertJsonPath('data.employee_id', $user->id)->assertJsonPath('data.clock_out', null)->json('data.id');
    $this->assertDatabaseHas('work_shifts', ['id' => $id, 'clock_in' => now()->format('Y-m-d H:i:s')]);
    $this->postJson('/api/v1/work-shifts')->assertConflict();
    $this->travel(8)->hours();
    $this->postJson('/api/v1/work-shifts/'.$id.'/clock-out')->assertOk()->assertJsonPath('data.id', $id);
    $this->assertDatabaseHas('work_shifts', ['id' => $id, 'clock_out' => now()->format('Y-m-d H:i:s')]);
    $this->travel(1)->minutes();
    $this->postJson('/api/v1/work-shifts/'.$id.'/clock-out')->assertConflict();
    $this->postJson('/api/v1/work-shifts')->assertCreated();
})->with(['admin', 'waiter', 'chef']);

test('workers see only their shifts admins see their restaurant and nobody clocks out another employee', function () {
    $this->actingAs($this->waiter, 'sanctum');
    $own = $this->postJson('/api/v1/work-shifts')->assertCreated()->json('data.id');
    $this->actingAs($this->chef, 'sanctum');
    $chef = $this->postJson('/api/v1/work-shifts')->assertCreated()->json('data.id');
    $this->actingAs($this->other, 'sanctum');
    $foreign = $this->postJson('/api/v1/work-shifts')->assertCreated()->json('data.id');
    $this->actingAs($this->waiter, 'sanctum')->getJson('/api/v1/work-shifts?employee_id='.$this->chef->id.'&restaurant_id='.$this->restaurantB->id)
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own);
    $this->getJson('/api/v1/work-shifts/'.$chef)->assertNotFound();
    $this->postJson('/api/v1/work-shifts/'.$chef.'/clock-out')->assertNotFound();
    $this->getJson('/api/v1/work-shifts/'.$foreign)->assertNotFound();
    $this->postJson('/api/v1/work-shifts/'.$foreign.'/clock-out')->assertNotFound();
    $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/work-shifts')->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/work-shifts/'.$chef)->assertOk();
    $this->getJson('/api/v1/work-shifts/'.$foreign)->assertNotFound();
    $this->postJson('/api/v1/work-shifts/'.$chef.'/clock-out')->assertNotFound();
});

test('shift identity and timestamps cannot be supplied by the client', function (string $field) {
    $this->actingAs($this->waiter, 'sanctum');
    $id = $this->postJson('/api/v1/work-shifts')->assertCreated()->json('data.id');
    $this->postJson('/api/v1/work-shifts', [$field => null])->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->postJson('/api/v1/work-shifts/'.$id.'/clock-out', [$field => null])->assertUnprocessable()->assertJsonValidationErrors($field);
})->with(['id', 'employee_id', 'restaurant_id', 'clock_in', 'clock_out', 'created_at', 'updated_at']);

test('shift close rolls back if saving fails after the update', function () {
    $this->actingAs($this->waiter, 'sanctum');
    $id = $this->postJson('/api/v1/work-shifts')->assertCreated()->json('data.id');
    $dispatcher = WorkShift::getEventDispatcher();
    WorkShift::setEventDispatcher(clone $dispatcher);
    WorkShift::updated(fn () => throw new RuntimeException('Shift write failed'));
    try {
        $this->postJson('/api/v1/work-shifts/'.$id.'/clock-out')->assertServerError();
    } finally {
        WorkShift::setEventDispatcher($dispatcher);
    }
    $this->assertDatabaseHas('work_shifts', ['id' => $id, 'clock_out' => null]);
});

test('shift history survives employee deletion and cannot be rewritten', function () {
    $this->actingAs($this->waiter, 'sanctum');
    $id = $this->postJson('/api/v1/work-shifts')->assertCreated()->json('data.id');
    $shift = WorkShift::findOrFail($id);
    expect(fn () => $shift->update(['employee_id' => $this->other->id]))->toThrow(HttpException::class);
    $shift->refresh();
    expect(fn () => $shift->update(['clock_in' => now()->subDay()]))->toThrow(HttpException::class);
    $shift->refresh();
    $this->postJson('/api/v1/work-shifts/'.$id.'/clock-out')->assertOk();
    $this->waiter->delete();
    $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/work-shifts/'.$id)->assertOk();
    expect(fn () => $shift->delete())->toThrow(HttpException::class);
    $this->actingAs($this->other, 'sanctum');
    expect(fn () => $shift->refresh()->update(['clock_out' => now()]))->toThrow(HttpException::class);
    auth()->forgetGuards();
    expect(fn () => WorkShift::count())->toThrow(HttpException::class);
});

test('non employees cannot access shift operations', function (string $type) {
    $this->actingAs($this->admin, 'sanctum');
    $id = $this->postJson('/api/v1/work-shifts')->assertCreated()->json('data.id');
    if ($type === 'guest') {
        auth()->forgetGuards();
    } else {
        $this->actingAs(User::factory()->create(['user_type' => $type]), 'sanctum');
    }
    $status = $type === 'guest' ? 401 : 403;
    $this->getJson('/api/v1/work-shifts')->assertStatus($status);
    $this->getJson('/api/v1/work-shifts/summary')->assertStatus($status);
    $this->getJson('/api/v1/work-shifts/'.$id)->assertStatus($status);
    $this->postJson('/api/v1/work-shifts')->assertStatus($status);
    $this->postJson('/api/v1/work-shifts/'.$id.'/clock-out')->assertStatus($status);
})->with(['guest', 'customer', 'super_admin']);

test('suspended restaurants cannot clock in using existing tokens', function () {
    $token = $this->waiter->createToken('test')->plainTextToken;
    $this->restaurantA->update(['status' => 'suspended']);
    $this->withToken($token)->postJson('/api/v1/work-shifts')->assertForbidden();
});

test('shift endpoints provide no generic update or delete operations', function () {
    $this->actingAs($this->waiter, 'sanctum');
    $id = $this->postJson('/api/v1/work-shifts')->assertCreated()->json('data.id');
    $this->patchJson('/api/v1/work-shifts/'.$id, ['clock_out' => now()->toISOString()])->assertMethodNotAllowed();
    $this->deleteJson('/api/v1/work-shifts/'.$id)->assertMethodNotAllowed();
});

test('shift resources return employee names without exposing employee credentials', function () {
    $this->actingAs($this->waiter, 'sanctum');
    $id = $this->postJson('/api/v1/work-shifts')->assertCreated()
        ->assertJsonPath('data.employee_name', $this->waiter->name)->json('data.id');
    $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/work-shifts')
        ->assertOk()->assertJsonPath('data.0.employee_name', $this->waiter->name)
        ->assertJsonMissingPath('data.0.pin')->assertJsonMissingPath('data.0.email');
    $this->getJson('/api/v1/work-shifts/'.$id)->assertOk()
        ->assertJsonPath('data.employee_name', $this->waiter->name);
});

test('attendance reuses weekly overtime in the restaurant timezone and scopes staff and restaurants', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-10 18:00:00', 'UTC'));
    $this->restaurantA->update(['timezone' => 'America/Mexico_City', 'overtime_weekly_hours' => '2.00']);
    $this->actingAs($this->waiter, 'sanctum');
    WorkShift::factory()->create(['employee_id' => $this->waiter->id,
        'clock_in' => '2026-11-09 05:00:00', 'clock_out' => '2026-11-09 07:00:00']);
    $previous = WorkShift::factory()->create(['employee_id' => $this->waiter->id,
        'clock_in' => '2026-11-10 14:00:00', 'clock_out' => '2026-11-10 16:00:00']);
    $active = WorkShift::factory()->create(['employee_id' => $this->waiter->id,
        'clock_in' => '2026-11-10 17:00:00', 'clock_out' => null]);
    WorkShift::factory()->create(['employee_id' => $this->admin->id,
        'clock_in' => '2026-11-10 14:00:00', 'clock_out' => '2026-11-10 15:00:00']);
    app(RestaurantContext::class)->run($this->restaurantB, fn () => WorkShift::factory()->create([
        'employee_id' => $this->other->id, 'clock_in' => '2026-11-10 14:00:00', 'clock_out' => '2026-11-10 15:00:00',
    ]));

    $this->getJson('/api/v1/work-shifts/summary?employee_id='.$this->other->id.'&restaurant_id='.$this->restaurantB->id)
        ->assertOk()->assertJsonPath('data.timezone', 'America/Mexico_City')
        ->assertJsonPath('data.personal.active.id', $active->id)->assertJsonPath('data.personal.previous.id', $previous->id)
        ->assertJsonPath('data.personal.today_seconds', 10800)
        ->assertJsonPath('data.attendance.from', '2026-11-09T06:00:00.000000Z')
        ->assertJsonPath('data.attendance.overtime_weekly_hours', '2.00')
        ->assertJsonCount(1, 'data.attendance.employees')
        ->assertJsonPath('data.attendance.employees.0.employee_id', $this->waiter->id)
        ->assertJsonPath('data.attendance.employees.0.regular_hours', '2.0000')
        ->assertJsonPath('data.attendance.employees.0.overtime_hours', '1.0000')
        ->assertJsonMissingPath('data.attendance.employees.0.hourly_rate')
        ->assertJsonMissingPath('data.attendance.employees.0.estimated_pay');

    $response = $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/work-shifts/summary')
        ->assertOk()->assertJsonPath('data.personal.active', null)->assertJsonCount(2, 'data.attendance.employees');
    expect(array_column($response->json('data.attendance.employees'), 'employee_id'))
        ->toContain($this->admin->id, $this->waiter->id)->not->toContain($this->other->id);
    $this->actingAs($this->chef, 'sanctum')->getJson('/api/v1/work-shifts/summary')
        ->assertOk()->assertJsonCount(0, 'data.attendance.employees')->assertJsonPath('data.personal.today_seconds', 0);
});

test('personal summary is independent of pagination and clips overnight work to local midnight', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-10 07:30:00', 'UTC'));
    $this->restaurantA->update(['timezone' => 'America/Mexico_City']);
    $this->actingAs($this->admin, 'sanctum');
    $active = WorkShift::factory()->create(['employee_id' => $this->admin->id,
        'clock_in' => '2026-11-10 04:00:00', 'clock_out' => null]);
    WorkShift::factory()->count(21)->create(['employee_id' => $this->waiter->id,
        'clock_in' => '2026-11-10 05:00:00', 'clock_out' => '2026-11-10 06:00:00']);
    $response = $this->getJson('/api/v1/work-shifts')->assertOk()->assertJsonCount(20, 'data');
    expect(array_column($response->json('data'), 'id'))->not->toContain($active->id);
    $this->getJson('/api/v1/work-shifts/summary')->assertOk()
        ->assertJsonPath('data.personal.active.id', $active->id)
        ->assertJsonPath('data.personal.previous', null)->assertJsonPath('data.personal.today_seconds', 5400);
});

test('attendance responds with an empty state without a fabricated personal shift', function () {
    $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/work-shifts/summary')->assertOk()
        ->assertJsonPath('data.personal.active', null)->assertJsonPath('data.personal.previous', null)
        ->assertJsonPath('data.personal.today_seconds', 0)->assertJsonCount(0, 'data.attendance.employees');
});

test('admins search employee names across paginated history within their restaurant', function () {
    $this->waiter->update(['name' => 'Ana Torres']);
    $this->other->update(['name' => 'Ana Torres']);
    $this->actingAs($this->admin, 'sanctum');
    WorkShift::factory()->count(21)->create(['employee_id' => $this->waiter->id]);
    WorkShift::factory()->create(['employee_id' => $this->chef->id]);
    app(RestaurantContext::class)->run($this->restaurantB, fn () => WorkShift::factory()->create(['employee_id' => $this->other->id]));

    $first = $this->getJson('/api/v1/work-shifts?search=%20Torres%20')->assertOk()
        ->assertJsonCount(20, 'data')->assertJsonPath('meta.total', 21)->assertJsonPath('meta.last_page', 2);
    expect(array_unique(array_column($first->json('data'), 'employee_id')))->toBe([$this->waiter->id]);
    expect($first->json('links.next'))->toContain('search=');
    $this->getJson('/api/v1/work-shifts?search=Torres&page=2')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 21)
        ->assertJsonPath('data.0.employee_name', 'Ana Torres');
    $this->getJson('/api/v1/work-shifts?search=Unknown')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/work-shifts?search=%20%20')->assertOk()->assertJsonPath('meta.total', 22);
});

test('search parameters never let staff view other employees or restaurants', function (string $role) {
    $this->actingAs($this->$role, 'sanctum');
    $own = WorkShift::factory()->create(['employee_id' => $this->$role->id]);
    WorkShift::factory()->create(['employee_id' => $this->admin->id]);
    $this->getJson('/api/v1/work-shifts?'.http_build_query([
        'search' => $this->admin->name, 'employee_id' => $this->admin->id, 'restaurant_id' => $this->restaurantB->id,
    ]))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);
})->with(['waiter', 'chef']);

test('shift search validates its type and maximum length', function () {
    $this->actingAs($this->admin, 'sanctum');
    $this->getJson('/api/v1/work-shifts?search[]=Ana')->assertUnprocessable()->assertJsonValidationErrors('search');
    $this->getJson('/api/v1/work-shifts?search='.str_repeat('a', 256))->assertUnprocessable()->assertJsonValidationErrors('search');
});
