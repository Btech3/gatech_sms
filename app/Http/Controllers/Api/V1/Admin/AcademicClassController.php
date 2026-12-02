<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicClass;
use App\Models\Course;
use App\Models\Instructor;
use App\Models\Intake;
use App\Models\Room;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\CampusAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AcademicClassController extends Controller
{
    public function index(Request $request, CampusAccess $campusAccess): JsonResponse
    {
        $actor = $this->actor($request);
        $query = AcademicClass::query()->with(['course:id,code,name', 'instructors:id,first_name,last_name']);
        if (! $actor->isBootstrapAdministrator()) {
            $campusIds = $campusAccess->queryFor($actor)->select('campuses.id');
            $query->whereIn('campus_id', $campusIds);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('campus_id')) {
            $query->where('campus_id', $request->integer('campus_id'));
        }
        $query->withCount([
            'enrollments as enrolled_count' => fn ($query) => $query->where('status', 'enrolled'),
        ]);

        return response()->json(['data' => $query->orderByDesc('starts_on')->paginate($request->integer('per_page', 50))]);
    }

    public function store(Request $request, CampusAccess $campusAccess, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'course_id' => ['required', 'integer', 'exists:courses,id'],
            'intake_id' => ['required', 'integer', 'exists:intakes,id'],
            'room_id' => ['nullable', 'integer', 'exists:rooms,id'],
            'name' => ['required', 'string', 'max:180'],
            'delivery_mode' => ['required', 'string', 'in:onsite,online,hybrid'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'capacity' => ['sometimes', 'integer', 'min:1'],
        ]);
        $actor = $this->actor($request);
        $campusAccess->findFor($actor, $validated['campus_id']);
        $course = Course::query()->findOrFail($validated['course_id']);
        if ($course->status !== 'active') {
            throw ValidationException::withMessages(['course_id' => ['Only active courses can be used to create classes.']]);
        }
        $intake = Intake::query()->findOrFail($validated['intake_id']);
        if ($intake->campus_id !== (int) $validated['campus_id'] || $intake->course_id !== (int) $validated['course_id']) {
            throw ValidationException::withMessages(['intake_id' => ['The intake must belong to the selected campus and course.']]);
        }
        if (! $intake->is_active) {
            throw ValidationException::withMessages(['intake_id' => ['The selected intake is inactive.']]);
        }
        $validated['capacity'] ??= $course->default_capacity;
        if ($validated['capacity'] === null) {
            throw ValidationException::withMessages(['capacity' => ['Capacity is required when the course has no default capacity.']]);
        }
        if (($validated['room_id'] ?? null) !== null) {
            $room = Room::query()->findOrFail($validated['room_id']);
            if ($room->campus_id !== (int) $validated['campus_id'] || $room->status !== Room::STATUS_ACTIVE) {
                throw ValidationException::withMessages(['room_id' => ['The room must be active and belong to the selected campus.']]);
            }
            if ($validated['capacity'] > $room->capacity && ! $actor->hasPermission('Classes.Override')) {
                throw ValidationException::withMessages(['capacity' => ['Class capacity cannot exceed room capacity without Classes.Override permission.']]);
            }
        }

        $academicClass = DB::transaction(function () use ($validated, $course, $actor, $auditLogger, $request): AcademicClass {
            $prefix = strtoupper(str($course->code)->substr(0, 12)->replaceMatches('/[^A-Z0-9]/', ''));
            $code = $prefix.'-'.now()->format('My').'-'.$this->nextClassSuffix($prefix);
            $academicClass = AcademicClass::query()->create([
                ...$validated,
                'code' => $code,
                'status' => 'draft',
            ]);
            $auditLogger->record($actor, 'Classes', 'created', 'academic_class', $academicClass->id, afterValues: $academicClass->only(['code', 'name', 'course_id', 'intake_id', 'capacity', 'status']), request: $request);

            return $academicClass;
        });

        return response()->json(['data' => $academicClass->load(['course', 'intake', 'room'])], 201);
    }

    public function show(Request $request, AcademicClass $academicClass, CampusAccess $campusAccess): JsonResponse
    {
        $actor = $this->actor($request);
        if (! $actor->isBootstrapAdministrator()) {
            $campusAccess->findFor($actor, $academicClass->campus_id);
        }

        return response()->json(['data' => $academicClass->load(['course', 'intake', 'room', 'instructors'])->loadCount(['enrollments as enrolled_count' => fn ($query) => $query->where('status', 'enrolled')])]);
    }

    public function publish(Request $request, AcademicClass $academicClass, CampusAccess $campusAccess, AuditLogger $auditLogger): JsonResponse
    {
        $actor = $this->actor($request);
        if (! $actor->isBootstrapAdministrator()) {
            $campusAccess->findFor($actor, $academicClass->campus_id);
        }
        if ($academicClass->status !== 'draft') {
            throw ValidationException::withMessages(['status' => ['Only a draft class can be published.']]);
        }
        $status = $academicClass->starts_on->isFuture() ? 'upcoming' : 'active';
        DB::transaction(function () use ($academicClass, $actor, $auditLogger, $request, $status): void {
            $academicClass->forceFill(['status' => $status])->save();
            $auditLogger->record($actor, 'Classes', 'published', 'academic_class', $academicClass->id, afterValues: ['status' => $status], request: $request);
        });

        return response()->json(['data' => $academicClass->refresh()]);
    }

    public function capacity(Request $request, AcademicClass $academicClass, CampusAccess $campusAccess, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'capacity' => ['required', 'integer', 'min:1'],
            'confirm_overroom' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $actor = $this->actor($request);
        if (! $actor->isBootstrapAdministrator()) {
            $campusAccess->findFor($actor, $academicClass->campus_id);
        }
        $enrolled = $academicClass->enrollments()->where('status', 'enrolled')->count();
        if ((int) $validated['capacity'] < $enrolled) {
            throw ValidationException::withMessages(['capacity' => ['Capacity cannot be lower than the current enrolled count.']]);
        }
        if ($academicClass->room_id !== null) {
            $roomCapacity = (int) $academicClass->room()->value('capacity');
            if ((int) $validated['capacity'] > $roomCapacity && ($validated['confirm_overroom'] ?? false) !== true) {
                throw ValidationException::withMessages(['confirm_overroom' => ['The requested capacity exceeds room capacity. Set confirm_overroom true and provide a reason.']]);
            }
            if ((int) $validated['capacity'] > $roomCapacity && ! $actor->hasPermission('Classes.Override')) {
                abort(403, 'Classes.Override permission is required to exceed room capacity.');
            }
            if ((int) $validated['capacity'] > $roomCapacity && empty($validated['reason'])) {
                throw ValidationException::withMessages(['reason' => ['A reason is required for over-room capacity.']]);
            }
        }
        DB::transaction(function () use ($academicClass, $validated, $actor, $auditLogger, $request): void {
            $before = $academicClass->capacity;
            $academicClass->update(['capacity' => $validated['capacity']]);
            $auditLogger->record($actor, 'Classes', 'capacity_changed', 'academic_class', $academicClass->id, beforeValues: ['capacity' => $before], afterValues: ['capacity' => $validated['capacity'], 'reason' => $validated['reason'] ?? null], request: $request);
        });

        return response()->json(['data' => $academicClass->refresh()]);
    }

    public function assignInstructor(Request $request, AcademicClass $academicClass, CampusAccess $campusAccess, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'instructor_id' => ['required', 'integer', 'exists:instructors,id'],
            'role' => ['required', 'string', 'in:lead,assistant'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
        ]);
        $actor = $this->actor($request);
        if (! $actor->isBootstrapAdministrator()) {
            $campusAccess->findFor($actor, $academicClass->campus_id);
        }
        $instructor = Instructor::query()->findOrFail($validated['instructor_id']);
        if ($instructor->status !== 'active') {
            throw ValidationException::withMessages(['instructor_id' => ['An inactive instructor cannot be assigned.']]);
        }

        $conflict = DB::table('class_instructors')
            ->join('classes', 'classes.id', '=', 'class_instructors.class_id')
            ->where('class_instructors.instructor_id', $instructor->id)
            ->where('classes.id', '!=', $academicClass->id)
            ->where(function ($query) use ($academicClass): void {
                $query->whereBetween('classes.starts_on', [$academicClass->starts_on->toDateString(), $academicClass->ends_on->toDateString()])
                    ->orWhereBetween('classes.ends_on', [$academicClass->starts_on->toDateString(), $academicClass->ends_on->toDateString()]);
            })
            ->exists();
        if ($conflict) {
            throw ValidationException::withMessages(['instructor_id' => ['The instructor has a conflicting class in this date range.']]);
        }

        DB::transaction(function () use ($academicClass, $instructor, $validated, $actor, $auditLogger, $request): void {
            $academicClass->instructors()->syncWithoutDetaching([
                $instructor->id => [
                    'role' => $validated['role'],
                    'effective_from' => $validated['effective_from'],
                    'effective_to' => $validated['effective_to'] ?? null,
                ],
            ]);
            $auditLogger->record($actor, 'Classes', 'instructor_assigned', 'academic_class', $academicClass->id, afterValues: ['instructor_id' => $instructor->id, 'role' => $validated['role']], request: $request);
        });

        return response()->json(['data' => $academicClass->refresh()->load('instructors')]);
    }

    public function roster(Request $request, AcademicClass $academicClass, CampusAccess $campusAccess): JsonResponse
    {
        $actor = $this->actor($request);
        if (! $actor->isBootstrapAdministrator()) {
            $campusAccess->findFor($actor, $academicClass->campus_id);
        }
        $isInstructor = $actor->roles()->where('roles.name', 'Instructor')->exists();
        if ($isInstructor && ! $academicClass->instructors()->where('instructors.user_id', $actor->id)->exists()) {
            abort(403, 'Instructors may only view rosters for their assigned classes.');
        }
        $students = $academicClass->enrollments()
            ->where('status', 'enrolled')
            ->with('student.applicant:id,first_name,last_name,email,phone')
            ->get()
            ->sortBy(fn ($enrollment) => mb_strtolower(($enrollment->student->applicant->last_name ?? '').' '.($enrollment->student->applicant->first_name ?? '')))
            ->values();

        return response()->json([
            'data' => $students->map(fn ($enrollment) => [
                'student_id' => $enrollment->student_id,
                'student_number' => $enrollment->student->student_number,
                'name' => trim(($enrollment->student->applicant->first_name ?? '').' '.($enrollment->student->applicant->last_name ?? '')),
                'email' => $enrollment->student->applicant->email ?? null,
                'phone' => $enrollment->student->applicant->phone ?? null,
            ]),
        ]);
    }

    public function close(Request $request, AcademicClass $academicClass, CampusAccess $campusAccess, AuditLogger $auditLogger): JsonResponse
    {
        $actor = $this->actor($request);
        if (! $actor->isBootstrapAdministrator()) {
            $campusAccess->findFor($actor, $academicClass->campus_id);
        }
        $unmarked = DB::table('scheduled_sessions as session')
            ->join('class_enrollments as enrollment', 'enrollment.class_id', '=', 'session.class_id')
            ->where('session.class_id', $academicClass->id)
            ->where('session.status', 'completed')
            ->where('enrollment.status', 'enrolled')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('attendance_records')
                    ->whereColumn('attendance_records.scheduled_session_id', 'session.id')
                    ->whereColumn('attendance_records.student_id', 'enrollment.student_id');
            })
            ->count();
        $unfinishedSessions = $academicClass->sessions()
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->count();
        if ($unfinishedSessions > 0 || $unmarked > 0) {
            $details = [];
            if ($unfinishedSessions > 0) {
                $details[] = "{$unfinishedSessions} session(s) are not completed or cancelled";
            }
            if ($unmarked > 0) {
                $details[] = "{$unmarked} enrolled student/session pair(s) are missing attendance records";
            }
            throw ValidationException::withMessages(['status' => implode('; ', $details)]);
        }
        DB::transaction(function () use ($academicClass, $actor, $auditLogger, $request): void {
            $academicClass->update(['status' => 'completed']);
            $academicClass->sessions()->where('status', '!=', 'cancelled')->update(['status' => 'completed']);
            DB::table('attendance_records')
                ->whereIn('scheduled_session_id', $academicClass->sessions()->select('id'))
                ->whereNull('locked_at')
                ->update(['locked_at' => now()]);
            $academicClass->enrollments()->where('status', 'enrolled')->update(['status' => 'completed']);
            $auditLogger->record($actor, 'Classes', 'closed', 'academic_class', $academicClass->id, afterValues: ['status' => 'completed'], request: $request);
        });

        return response()->json(['data' => $academicClass->refresh()]);
    }

    private function nextClassSuffix(string $prefix): string
    {
        $count = AcademicClass::query()->where('code', 'like', $prefix.'-%')->count() + 1;

        return chr(64 + $count);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
