<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RecurringAttendanceSchedule;
use App\Support\AuditTrail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class RecurringAttendanceScheduleController extends Controller
{
    public function index(): JsonResponse
    {
        $schedules = RecurringAttendanceSchedule::query()
            ->withCount('sessions')
            ->latest('id')
            ->paginate(20);
        $schedules->getCollection()->transform(function (RecurringAttendanceSchedule $schedule): array {
            return [
                ...$schedule->toArray(),
                'token' => Crypt::decryptString($schedule->encrypted_link_token),
            ];
        });

        return response()->json($schedules)->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'congregation' => ['required', Rule::in(['tagalog', 'english'])],
            'service_time' => ['required', 'date_format:H:i'],
        ]);
        $token = bin2hex(random_bytes(32));

        $schedule = DB::transaction(function () use ($request, $data, $token): RecurringAttendanceSchedule {
            $schedule = RecurringAttendanceSchedule::query()->create([
                ...$data,
                'day_of_week' => 0,
                'link_token_hash' => hash('sha256', $token),
                'encrypted_link_token' => Crypt::encryptString($token),
                'is_active' => true,
                'created_by' => $request->user()->id,
            ]);
            AuditTrail::record('attendance.recurring_schedule_created', $schedule, [], [
                'title' => $schedule->title,
                'congregation' => $schedule->congregation,
                'service_time' => $schedule->service_time,
                'is_active' => true,
            ]);

            return $schedule;
        });

        return response()->json([
            'message' => 'Recurring attendance schedule created.',
            'schedule' => [...$schedule->toArray(), 'token' => $token],
        ], 201);
    }

    public function update(Request $request, RecurringAttendanceSchedule $schedule): JsonResponse
    {
        $data = $request->validate([
            'is_active' => ['sometimes', 'required', 'boolean'],
            'service_time' => ['sometimes', 'required', 'date_format:H:i'],
        ]);
        abort_if($data === [], 422, 'At least one schedule field must be updated.');

        $updated = DB::transaction(function () use ($schedule, $data): RecurringAttendanceSchedule {
            $locked = RecurringAttendanceSchedule::query()
                ->whereKey($schedule->id)
                ->lockForUpdate()
                ->firstOrFail();
            $before = $locked->only(['is_active', 'service_time']);
            $locked->update($data);
            AuditTrail::record('attendance.recurring_schedule_updated', $locked, $before, $data);

            return $locked->refresh();
        });

        return response()->json([
            'message' => 'Recurring attendance schedule updated.',
            'schedule' => [
                ...$updated->toArray(),
                'token' => Crypt::decryptString($updated->encrypted_link_token),
            ],
        ]);
    }
}
