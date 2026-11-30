<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicClass;
use App\Models\ScheduledSession;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\CampusAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ScheduleController extends Controller
{
    public function index(Request $request, CampusAccess $campusAccess): JsonResponse
    {
        $actor = $this->actor($request);
        $query = ScheduledSession::query()->with(['academicClass:id,code,name,campus_id', 'room:id,name', 'instructor:id,first_name,last_name']);
        if (! $actor->isBootstrapAdministrator()) {
            $campusIds = $campusAccess->queryFor($actor)->select('campuses.id');
            $query->whereHas('academicClass', fn ($class) => $class->whereIn('campus_id', $campusIds));
        }
        if ($request->filled('class_id')) {
            $query->where('class_id', $request->integer('class_id'));
        }
        if ($request->filled('from')) {
            $query->where('starts_at', '>=', $request->date('from')->startOfDay());
        }
        if ($request->filled('to')) {
            $query->where('ends_at', '<=', $request->date('to')->endOfDay());
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        return response()->json(['data' => $query->orderBy('starts_at')->paginate($request->integer('per_page', 50))]);
    }

    public function store(Request $request, CampusAccess $campusAccess, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'class_id' => ['required', 'integer', 'exists:classes,id'],
            'room_id' => ['required', 'integer', 'exists:rooms,id'],
            'instructor_id' => ['nullable', 'integer', 'exists:instructors,id'],
            'title' => ['required', 'string', 'max:180'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
        ]);
        $actor = $this->actor($request);
        $academicClass = AcademicClass::query()->whereKey($validated['class_id'])->firstOrFail();
        if (! $actor->isBootstrapAdministrator()) {
            $campusAccess->findFor($actor, $academicClass->campus_id);
        }
        $room = \App\Models\Room::query()->whereKey($validated['room_id'])->firstOrFail();
        if ($room->campus_id !== $academicClass->campus_id) {
            throw ValidationException::withMessages(['room_id' => ['The room must belong to the class campus.']]);
        }
        $conflict = ScheduledSession::query()
            ->where('room_id', $room->id)
            ->where('status', '!=', 'cancelled')
            ->where(function ($query) use ($validated): void {
                $query->where('starts_at', '<', $validated['ends_at'])
                    ->where('ends_at', '>', $validated['starts_at']);
            })
            ->exists();
        if ($conflict) {
            throw ValidationException::withMessages(['starts_at' => ['The room has another session in this time range.']]);
        }

        $session = DB::transaction(function () use ($validated, $actor, $auditLogger, $request): ScheduledSession {
            $session = ScheduledSession::query()->create([
                ...$validated,
                'status' => 'scheduled',
            ]);
            $auditLogger->record($actor, 'Schedule', 'created', 'scheduled_session', $session->id, afterValues: $session->only(['class_id', 'room_id', 'instructor_id', 'starts_at', 'ends_at', 'status']), request: $request);

            return $session;
        });

        return response()->json(['data' => $session->load(['academicClass', 'room', 'instructor'])], 201);
    }

    public function cancel(Request $request, ScheduledSession $session, CampusAccess $campusAccess, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $actor = $this->actor($request);
        $academicClass = $session->academicClass;
        if ($academicClass !== null && ! $actor->isBootstrapAdministrator()) {
            $campusAccess->findFor($actor, $academicClass->campus_id);
        }
        DB::transaction(function () use ($session, $validated, $actor, $auditLogger, $request): void {
            $session->update(['status' => 'cancelled']);
            $auditLogger->record($actor, 'Schedule', 'cancelled', 'scheduled_session', $session->id, afterValues: ['status' => 'cancelled', 'reason' => $validated['reason']], request: $request);
        });

        return response()->json(['data' => $session->refresh()]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
