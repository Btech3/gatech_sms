<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\ClassEnrollment;
use App\Models\ScheduledSession;
use App\Models\Student;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\CampusAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceController extends Controller
{
    public function store(Request $request, ScheduledSession $session, CampusAccess $campusAccess, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'records' => ['required', 'array', 'min:1'],
            'records.*.student_id' => ['required', 'integer', 'exists:students,id', 'distinct'],
            'records.*.status' => ['required', 'string', 'in:present,absent,late,excused'],
            'records.*.reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $actor = $this->actor($request);
        $academicClass = $session->academicClass;
        if ($academicClass !== null && ! $actor->isBootstrapAdministrator()) {
            $campusAccess->findFor($actor, $academicClass->campus_id);
        }
        if ($session->status === 'cancelled') {
            throw ValidationException::withMessages(['session' => ['Attendance cannot be marked for a cancelled session.']]);
        }
        if ($academicClass === null) {
            throw ValidationException::withMessages(['session' => ['Attendance requires a session linked to a class.']]);
        }
        if ($session->starts_at->isFuture()) {
            throw ValidationException::withMessages(['session' => ['Attendance cannot be marked before the session starts.']]);
        }
        $windowValue = DB::table('system_settings')->where('key', 'attendance.marking_window_minutes')->value('value');
        $windowMinutes = $windowValue === null ? 2880 : (int) json_decode((string) $windowValue, true);
        if ($session->starts_at->lt(now()->subMinutes($windowMinutes))) {
            throw ValidationException::withMessages(['session' => ['The attendance marking window has expired.']]);
        }
        $isInstructor = $actor->roles()->where('roles.name', 'Instructor')->exists();
        if ($isInstructor && ! $academicClass->instructors()
            ->where('instructors.user_id', $actor->id)
            ->wherePivot('effective_from', '<=', $session->starts_at->toDateString())
            ->where(function ($query) use ($session): void {
                $query->whereNull('class_instructors.effective_to')
                    ->orWhere('class_instructors.effective_to', '>=', $session->starts_at->toDateString());
            })
            ->exists()) {
            abort(403, 'Instructors may only mark attendance for their assigned classes.');
        }

        DB::transaction(function () use ($validated, $session, $actor, $auditLogger, $request): void {
            $students = Student::query()
                ->whereIn('id', array_column($validated['records'], 'student_id'))
                ->lockForUpdate()
                ->get(['id', 'status'])
                ->keyBy('id');

            if ($students->contains(fn (Student $student): bool => $student->status === Student::STATUS_GRADUATED)) {
                throw ValidationException::withMessages([
                    'records' => ['Attendance cannot be changed for a graduated student.'],
                ]);
            }

            foreach ($validated['records'] as $record) {
                if (! ClassEnrollment::query()
                    ->where('class_id', $session->class_id)
                    ->where('student_id', $record['student_id'])
                    ->where('status', 'enrolled')
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'records' => ["Student {$record['student_id']} is not enrolled in this class."],
                    ]);
                }
                $existing = AttendanceRecord::query()
                    ->where('scheduled_session_id', $session->id)
                    ->where('student_id', $record['student_id'])
                    ->first();
                if ($existing?->locked_at !== null) {
                    throw ValidationException::withMessages([
                        'records' => ['Locked attendance must be changed through the correction endpoint.'],
                    ]);
                }
                $attendance = AttendanceRecord::query()->updateOrCreate(
                    ['scheduled_session_id' => $session->id, 'student_id' => $record['student_id']],
                    [
                        'status' => $record['status'],
                        'reason' => $record['reason'] ?? null,
                        'marked_by' => $actor->id,
                        'marked_at' => now(),
                        'locked_at' => now(),
                    ],
                );
                $auditLogger->record($actor, 'Attendance', 'marked', 'attendance_record', $attendance->id, afterValues: ['session_id' => $session->id, 'student_id' => $record['student_id'], 'status' => $record['status']], request: $request);
            }
        });

        return response()->json(['data' => $session->attendanceRecords()->with('student')->get()]);
    }

    public function update(Request $request, ScheduledSession $session, AttendanceRecord $record, CampusAccess $campusAccess, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:present,absent,late,excused'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $actor = $this->actor($request);
        $academicClass = $session->academicClass;
        if ($academicClass !== null && ! $actor->isBootstrapAdministrator()) {
            $campusAccess->findFor($actor, $academicClass->campus_id);
        }
        if ($record->scheduled_session_id !== $session->id) {
            abort(404);
        }
        if ($academicClass === null) {
            abort(404);
        }
        $isAdministrator = $this->isAdministrator($actor);
        if ($record->marked_at?->lt(now()->subDays(30)) && ! $isAdministrator) {
            abort(403, 'Only an Academy Administrator may correct attendance after 30 days.');
        }
        if ($academicClass->status === 'completed' && ! $isAdministrator) {
            abort(403, 'Only an Academy Administrator may correct attendance after class closure.');
        }
        DB::transaction(function () use ($record, $validated, $actor, $auditLogger, $request): void {
            $student = Student::query()->whereKey($record->student_id)->lockForUpdate()->firstOrFail();

            if ($student->status === Student::STATUS_GRADUATED) {
                throw ValidationException::withMessages([
                    'status' => ['Attendance cannot be changed for a graduated student.'],
                ]);
            }

            $lockedRecord = AttendanceRecord::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
            $before = $lockedRecord->status;
            $lockedRecord->update([
                'status' => $validated['status'],
                'reason' => $validated['reason'],
                'marked_by' => $actor->id,
                'marked_at' => now(),
            ]);
            $auditLogger->record($actor, 'Attendance', 'corrected', 'attendance_record', $lockedRecord->id, beforeValues: ['status' => $before], afterValues: ['status' => $validated['status'], 'reason' => $validated['reason']], request: $request);
        });

        return response()->json(['data' => $record->refresh()]);
    }

    public function export(Request $request, CampusAccess $campusAccess, AuditLogger $auditLogger): StreamedResponse
    {
        $filters = $request->validate([
            'class_id' => ['sometimes', 'integer', 'exists:classes,id'],
            'session_id' => ['sometimes', 'integer', 'exists:scheduled_sessions,id'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ]);
        $actor = $this->actor($request);
        $query = AttendanceRecord::query()->with(['session.academicClass', 'student.applicant']);
        if (! $actor->isBootstrapAdministrator()) {
            $campusIds = $campusAccess->queryFor($actor)->select('campuses.id');
            $query->whereHas('session.academicClass', fn ($class) => $class->whereIn('campus_id', $campusIds));
        }
        if (isset($filters['class_id'])) {
            $query->whereHas('session', fn ($session) => $session->where('class_id', $filters['class_id']));
        }
        if (isset($filters['session_id'])) {
            $query->where('scheduled_session_id', $filters['session_id']);
        }
        if (isset($filters['from'])) {
            $query->whereHas('session', fn ($session) => $session->whereDate('starts_at', '>=', $filters['from']));
        }
        if (isset($filters['to'])) {
            $query->whereHas('session', fn ($session) => $session->whereDate('starts_at', '<=', $filters['to']));
        }
        $count = (clone $query)->count();
        $generatedAt = now()->toIso8601String();
        $auditLogger->record(
            $actor,
            'Attendance',
            'exported',
            'attendance_export',
            null,
            afterValues: ['filters' => $filters, 'record_count' => $count],
            request: $request,
        );

        return response()->streamDownload(function () use ($query, $filters, $generatedAt): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['Generated at', $generatedAt]);
            fputcsv($output, ['Filters', json_encode($filters, JSON_THROW_ON_ERROR)]);
            fputcsv($output, []);
            fputcsv($output, ['student_id', 'student_number', 'student_name', 'class_code', 'session_id', 'status', 'marked_at']);
            foreach ($query->orderBy('attendance_records.id')->lazyById(500, 'attendance_records.id') as $record) {
                $applicant = $record->student->applicant;
                fputcsv($output, [
                    $record->student_id,
                    $record->student->student_number,
                    trim(($applicant->first_name ?? '').' '.($applicant->last_name ?? '')),
                    $record->session->academicClass->code ?? '',
                    $record->scheduled_session_id,
                    $record->status,
                    $record->marked_at?->toIso8601String(),
                ]);
            }
            fclose($output);
        }, 'attendance.csv', ['Content-Type' => 'text/csv']);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }

    private function isAdministrator(User $user): bool
    {
        return $user->isBootstrapAdministrator()
            || $user->roles()->whereIn('roles.name', ['Academy Administrator', 'System Administrator'])->exists();
    }
}
