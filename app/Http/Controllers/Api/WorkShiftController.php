<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Cash\WorkShiftRequest;
use App\Http\Resources\WorkShiftResource;
use App\Models\Employee;
use App\Models\WorkShift;
use App\Services\Reports\LaborReports;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class WorkShiftController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:255']]);
        $search = trim($filters['search'] ?? '');
        $query = WorkShift::with('employee.user:id,name')->orderByDesc('clock_in')->orderByDesc('id');
        if ($request->user()->employee->role !== 'admin') {
            $query->where('employee_id', $request->user()->id);
        } elseif ($search !== '') {
            $query->whereHas('employee.user', fn (Builder $user) => $user->where('name', 'like', '%'.$search.'%'));
        }

        return WorkShiftResource::collection($query->paginate(20)->withQueryString());
    }

    public function summary(Request $request, LaborReports $reports): JsonResponse
    {
        $user = $request->user();
        $restaurant = $user->employee->restaurant;
        $now = CarbonImmutable::now($restaurant->timezone);
        $today = $now->startOfDay();
        $week = $now->startOfWeek(CarbonInterface::MONDAY);
        $ownShifts = WorkShift::where('employee_id', $user->id);
        $active = (clone $ownShifts)->whereNull('clock_out')->orderByDesc('clock_in')->orderByDesc('id')->first();
        $previous = (clone $ownShifts)->whereNotNull('clock_out')->orderByDesc('clock_out')->orderByDesc('id')->first();
        $todaySeconds = (clone $ownShifts)->where('clock_in', '<', $now->utc())
            ->where(fn (Builder $query) => $query->whereNull('clock_out')->orWhere('clock_out', '>', $today->utc()))
            ->get()->sum(fn (WorkShift $shift) => max(0,
                min($shift->clock_out?->timestamp ?? $now->timestamp, $now->timestamp)
                - max($shift->clock_in->timestamp, $today->timestamp)));
        $payroll = $reports->payroll($week, $now, $user->employee->role === 'admin' ? [] : ['employee_id' => $user->id]);

        return response()->json(['data' => [
            'timezone' => $restaurant->timezone,
            'as_of' => $now->toISOString(),
            'personal' => [
                'active' => $active ? new WorkShiftResource($active) : null,
                'previous' => $previous ? new WorkShiftResource($previous) : null,
                'today_seconds' => $todaySeconds,
            ],
            'attendance' => [
                'from' => $week->toISOString(),
                'until' => $now->toISOString(),
                'overtime_weekly_hours' => $payroll['overtime_weekly_hours'],
                'employees' => $payroll['employees']->map(fn (array $employee) => [
                    'employee_id' => $employee['employee_id'],
                    'employee_name' => $employee['employee_name'],
                    'regular_hours' => $employee['regular_hours'],
                    'overtime_hours' => $employee['overtime_hours'],
                ]),
            ],
        ]]);
    }

    public function show(Request $request, WorkShift $workShift): WorkShiftResource
    {
        abort_unless($request->user()->employee->role === 'admin' || $workShift->employee_id === $request->user()->id, 404);

        return new WorkShiftResource($workShift);
    }

    public function store(WorkShiftRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $employee = Employee::active()->whereKey($request->user()->id)->lockForUpdate()->first();
            abort_unless($employee, 403);
            abort_if(WorkShift::where('employee_id', $employee->user_id)->whereNull('clock_out')->exists(), 409, __('Ya tienes un turno abierto.'));
            $shift = WorkShift::create(['employee_id' => $employee->user_id, 'clock_in' => now()]);

            return (new WorkShiftResource($shift))->response()->setStatusCode(201);
        });
    }

    public function clockOut(WorkShiftRequest $request, WorkShift $workShift): WorkShiftResource
    {
        abort_unless($workShift->employee_id === $request->user()->id, 404);

        return DB::transaction(function () use ($request, $workShift) {
            abort_unless(Employee::active()->whereKey($request->user()->id)->lockForUpdate()->first(), 403);
            $shift = WorkShift::whereKey($workShift->id)->lockForUpdate()->firstOrFail();
            abort_if($shift->clock_out !== null, 409, __('El turno ya está cerrado.'));
            $shift->update(['clock_out' => now()]);

            return new WorkShiftResource($shift);
        });
    }
}
