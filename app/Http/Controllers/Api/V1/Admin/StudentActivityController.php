<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\ClassEnrollment;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\ScheduledSession;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\StudentGroupMembership;
use App\Models\User;
use App\Services\Authorization\CampusAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentActivityController extends Controller
{
    public function index(Request $request, Student $student, CampusAccess $campusAccess): JsonResponse
    {
        $validated = $request->validate([
            'module' => ['sometimes', 'string', 'max:50'],
            'action' => ['sometimes', 'string', 'max:80'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'in:25,50,100'],
        ]);
        $student = $this->findStudent($request, $student, $campusAccess);
        $applicationIds = Application::query()->where('applicant_id', $student->applicant_id)->select('id');
        $classEnrollmentIds = ClassEnrollment::query()->where('student_id', $student->id)->select('id');
        $attendanceIds = AttendanceRecord::query()->where('student_id', $student->id)->select('id');
        $classIds = ClassEnrollment::query()->where('student_id', $student->id)->select('class_id');
        $sessionIds = ScheduledSession::query()->whereIn('class_id', $classIds)->select('id');
        $groupIds = StudentGroupMembership::query()->where('student_id', $student->id)->select('student_group_id');
        $invoiceIds = Invoice::query()->where('student_id', $student->id)->select('id');
        $paymentIds = Payment::query()->where('student_id', $student->id)->select('id');
        $documentIds = StudentDocument::query()->where('student_id', $student->id)->withTrashed()->select('id');

        $query = AuditLog::query()
            ->with('user:id,name')
            ->where(function (Builder $events) use (
                $student,
                $applicationIds,
                $classEnrollmentIds,
                $attendanceIds,
                $sessionIds,
                $groupIds,
                $invoiceIds,
                $paymentIds,
                $documentIds,
            ): void {
                $events->where(fn (Builder $query) => $query
                    ->where('entity_type', 'student')
                    ->where('entity_id', $student->id))
                    ->orWhere(fn (Builder $query) => $query
                        ->where('entity_type', 'applicant')
                        ->where('entity_id', $student->applicant_id))
                    ->orWhere(fn (Builder $query) => $query
                        ->where('entity_type', 'application')
                        ->whereIn('entity_id', $applicationIds))
                    ->orWhere(fn (Builder $query) => $query
                        ->where('entity_type', 'class_enrollment')
                        ->whereIn('entity_id', $classEnrollmentIds))
                    ->orWhere(fn (Builder $query) => $query
                        ->where('entity_type', 'attendance_record')
                        ->whereIn('entity_id', $attendanceIds))
                    ->orWhere(fn (Builder $query) => $query
                        ->where('entity_type', 'scheduled_session')
                        ->whereIn('entity_id', $sessionIds))
                    ->orWhere(fn (Builder $query) => $query
                        ->where('entity_type', 'student_group')
                        ->whereIn('entity_id', $groupIds))
                    ->orWhere(fn (Builder $query) => $query
                        ->where('entity_type', 'invoice')
                        ->whereIn('entity_id', $invoiceIds))
                    ->orWhere(fn (Builder $query) => $query
                        ->where('entity_type', 'payment')
                        ->whereIn('entity_id', $paymentIds))
                    ->orWhere(fn (Builder $query) => $query
                        ->where('entity_type', 'student_document')
                        ->whereIn('entity_id', $documentIds));
            });

        if (isset($validated['module'])) {
            $query->where('module', $validated['module']);
        }
        if (isset($validated['action'])) {
            $query->where('action', $validated['action']);
        }
        if (isset($validated['from'])) {
            $query->whereDate('created_at', '>=', $validated['from']);
        }
        if (isset($validated['to'])) {
            $query->whereDate('created_at', '<=', $validated['to']);
        }

        return response()->json([
            'data' => $query
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate($validated['per_page'] ?? 25)
                ->through(fn (AuditLog $event): array => [
                    'id' => $event->id,
                    'module' => $event->module,
                    'action' => $event->action,
                    'entity_type' => $event->entity_type,
                    'entity_id' => $event->entity_id,
                    'before' => $event->before_values,
                    'after' => $event->after_values,
                    'actor' => $event->user?->only(['id', 'name']),
                    'ip_address' => $event->ip_address,
                    'occurred_at' => $event->created_at?->toIso8601String(),
                ]),
        ]);
    }

    private function findStudent(Request $request, Student $student, CampusAccess $campusAccess): Student
    {
        $actor = $this->actor($request);
        $query = Student::query()->whereKey($student->id);

        if (! $actor->isBootstrapAdministrator()) {
            $query->whereIn('campus_id', $campusAccess->queryFor($actor)->select('campuses.id'));
        }

        return $query->firstOrFail();
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
