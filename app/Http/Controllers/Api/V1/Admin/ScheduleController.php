<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicClass;
use App\Models\Instructor;
use App\Models\Room;
use App\Models\ScheduledSession;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\CampusAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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
        if (! in_array($academicClass->status, ['active', 'upcoming'], true)) {
            throw ValidationException::withMessages(['class_id' => ['Sessions can only be scheduled for published classes.']]);
        }
        $startsAt = Carbon::parse($validated['starts_at']);
        $endsAt = Carbon::parse($validated['ends_at']);
        if ($startsAt->toDateString() < $academicClass->starts_on->toDateString()
            || $endsAt->toDateString() > $academicClass->ends_on->toDateString()) {
            throw ValidationException::withMessages(['starts_at' => ['The session must fall within the class date range.']]);
        }
        $room = Room::query()->whereKey($validated['room_id'])->firstOrFail();
        if ($room->campus_id !== $academicClass->campus_id || $room->status !== Room::STATUS_ACTIVE) {
            throw ValidationException::withMessages(['room_id' => ['The room must be active and belong to the class campus.']]);
        }
        $roomConflict = ScheduledSession::query()
            ->where('room_id', $room->id)
            ->where('status', '!=', 'cancelled')
            ->where(function ($query) use ($validated): void {
                $query->where('starts_at', '<', $validated['ends_at'])
                    ->where('ends_at', '>', $validated['starts_at']);
            })
            ->exists();
        if ($roomConflict) {
            throw ValidationException::withMessages(['starts_at' => ['The room has another session in this time range.']]);
        }
        if (($validated['instructor_id'] ?? null) !== null) {
            $instructor = Instructor::query()->findOrFail($validated['instructor_id']);
            if ($instructor->status !== 'active') {
                throw ValidationException::withMessages(['instructor_id' => ['An inactive instructor cannot be scheduled.']]);
            }
            $assigned = $academicClass->instructors()
                ->whereKey($validated['instructor_id'])
                ->wherePivot('effective_from', '<=', $startsAt->toDateString())
                ->where(function ($query) use ($startsAt): void {
                    $query->whereNull('class_instructors.effective_to')
                        ->orWhere('class_instructors.effective_to', '>=', $startsAt->toDateString());
                })
                ->exists();
            if (! $assigned) {
                throw ValidationException::withMessages(['instructor_id' => ['The instructor must have an active assignment to this class on the session date.']]);
            }
            $instructorConflict = ScheduledSession::query()
                ->where('instructor_id', $validated['instructor_id'])
                ->where('status', '!=', 'cancelled')
                ->where('starts_at', '<', $validated['ends_at'])
                ->where('ends_at', '>', $validated['starts_at'])
                ->exists();
            if ($instructorConflict) {
                throw ValidationException::withMessages(['instructor_id' => ['The instructor already has a session in this time range.']]);
            }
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
        if ($session->status !== 'scheduled') {
            throw ValidationException::withMessages(['status' => ['Only a scheduled session can be cancelled.']]);
        }
        if ($session->attendanceRecords()->exists()) {
            throw ValidationException::withMessages(['session' => ['A session with submitted attendance cannot be cancelled.']]);
        }
        DB::transaction(function () use ($session, $validated, $actor, $auditLogger, $request): void {
            $before = $session->status;
            $session->update(['status' => 'cancelled']);
            $auditLogger->record($actor, 'Schedule', 'cancelled', 'scheduled_session', $session->id, beforeValues: ['status' => $before], afterValues: ['status' => 'cancelled', 'reason' => $validated['reason']], request: $request);
        });

        return response()->json(['data' => $session->refresh()]);
    }

    public function complete(Request $request, ScheduledSession $session, CampusAccess $campusAccess, AuditLogger $auditLogger): JsonResponse
    {
        $actor = $this->actor($request);
        $academicClass = $session->academicClass;
        if ($academicClass === null) {
            throw ValidationException::withMessages(['session' => ['Only class-linked sessions can be completed.']]);
        }
        if (! $actor->isBootstrapAdministrator()) {
            $campusAccess->findFor($actor, $academicClass->campus_id);
        }
        if ($session->status !== 'scheduled') {
            throw ValidationException::withMessages(['status' => ['Only a scheduled session can be completed.']]);
        }
        if ($session->ends_at->isFuture()) {
            throw ValidationException::withMessages(['status' => ['A session cannot be completed before its scheduled end time.']]);
        }
        $unmarked = DB::table('class_enrollments as enrollment')
            ->where('enrollment.class_id', $academicClass->id)
            ->where('enrollment.status', 'enrolled')
            ->whereNotExists(function ($query) use ($session): void {
                $query->selectRaw('1')
                    ->from('attendance_records')
                    ->whereColumn('attendance_records.student_id', 'enrollment.student_id')
                    ->where('attendance_records.scheduled_session_id', $session->id);
            })
            ->count();
        if ($unmarked > 0) {
            throw ValidationException::withMessages([
                'attendance' => ["Attendance is missing for {$unmarked} enrolled student(s)."],
            ]);
        }

        DB::transaction(function () use ($session, $actor, $auditLogger, $request): void {
            $session->update(['status' => 'completed']);
            $session->attendanceRecords()->whereNull('locked_at')->update(['locked_at' => now()]);
            $auditLogger->record($actor, 'Schedule', 'completed', 'scheduled_session', $session->id, afterValues: ['status' => 'completed'], request: $request);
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
