<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\AttendanceRecord;
use App\Models\ClassEnrollment;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\ScheduledSession;
use App\Models\Student;
use App\Models\User;
use App\Services\Authorization\CampusAccess;
use App\Services\Finance\InvoiceBalance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentProfileController extends Controller
{
    public function admissions(Request $request, Student $student, CampusAccess $campusAccess): JsonResponse
    {
        $student = $this->findStudent($request, $student, $campusAccess);
        $applications = Application::query()
            ->where('applicant_id', $student->applicant_id)
            ->where('campus_id', $student->campus_id)
            ->with(['course:id,code,name', 'intake:id,name,starts_on', 'reviewer:id,name', 'admissionLetter:id,application_id,letter_number,issued_at'])
            ->latest('created_at')
            ->get()
            ->map(fn (Application $application): array => [
                'id' => $application->id,
                'application_number' => $application->application_number,
                'status' => $application->status,
                'submitted_at' => $application->submitted_at?->toIso8601String(),
                'decision_at' => $application->decision_at?->toIso8601String(),
                'decision_reason' => $application->decision_reason,
                'reviewer' => $application->reviewer?->only(['id', 'name']),
                'course' => $application->course?->only(['id', 'code', 'name']),
                'intake' => $application->intake?->only(['id', 'name', 'starts_on']),
                'admission_letter' => $application->admissionLetter?->only(['letter_number', 'issued_at']),
                'url' => route('api.v1.admin.applications.show', $application),
            ]);

        return response()->json(['data' => $applications]);
    }

    public function enrollments(Request $request, Student $student, CampusAccess $campusAccess): JsonResponse
    {
        $student = $this->findStudent($request, $student, $campusAccess);
        $enrollments = $student->enrollments()
            ->with(['course:id,code,name,status', 'intake:id,name,starts_on'])
            ->latest()
            ->get()
            ->map(fn ($enrollment): array => [
                'id' => $enrollment->id,
                'status' => $enrollment->status,
                'created_at' => $enrollment->created_at?->toIso8601String(),
                'course' => $enrollment->course?->only(['id', 'code', 'name', 'status']),
                'intake' => $enrollment->intake?->only(['id', 'name', 'starts_on']),
                'url' => route('api.v1.admin.applications.index', ['intake_id' => $enrollment->intake_id]),
            ]);
        $placements = ClassEnrollment::query()
            ->where('student_id', $student->id)
            ->with([
                'academicClass:id,code,name,course_id,intake_id,status,starts_on,ends_on',
                'academicClass.course:id,code,name',
                'academicClass.intake:id,name',
                'academicClass.instructors.user:id,name',
                'academicClass.sessions:id,class_id,title,starts_at,ends_at,status,room_id,instructor_id',
                'academicClass.sessions.room:id,name',
                'academicClass.sessions.instructor:id,user_id',
                'academicClass.sessions.instructor.user:id,name',
            ])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (ClassEnrollment $placement): array => [
                'id' => $placement->id,
                'status' => $placement->status,
                'effective_on' => $placement->effective_on?->toDateString(),
                'class' => $placement->academicClass?->only(['id', 'code', 'name', 'status', 'starts_on', 'ends_on']),
                'course' => $placement->academicClass?->course?->only(['id', 'code', 'name']),
                'intake' => $placement->academicClass?->intake?->only(['id', 'name']),
                'instructors' => $placement->academicClass?->instructors
                    ->map(fn ($instructor): array => [
                        'id' => $instructor->id,
                        'name' => $instructor->user?->name,
                        'role' => $instructor->pivot->role,
                    ])->values(),
                'schedule' => $placement->academicClass?->sessions
                    ->sortBy('starts_at')
                    ->map(fn ($session): array => [
                        'id' => $session->id,
                        'title' => $session->title,
                        'starts_at' => $session->starts_at?->toIso8601String(),
                        'ends_at' => $session->ends_at?->toIso8601String(),
                        'status' => $session->status,
                        'room' => $session->room?->name,
                        'instructor' => $session->instructor?->user?->name,
                    ])->values(),
                'url' => route('api.v1.admin.classes.show', $placement->class_id),
            ]);

        return response()->json([
            'data' => ['enrollments' => $enrollments, 'class_placements' => $placements],
        ]);
    }

    public function attendance(Request $request, Student $student, CampusAccess $campusAccess): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'in:25,50,100'],
        ]);
        $student = $this->findStudent($request, $student, $campusAccess);
        $query = AttendanceRecord::query()
            ->with([
                'session:id,class_id,title,starts_at,ends_at,status',
                'session.academicClass:id,code,name,course_id',
                'session.academicClass.course:id,code,name',
            ])
            ->where('student_id', $student->id)
            ->whereHas('session', function (Builder $sessions) use ($validated): void {
                if (isset($validated['from'])) {
                    $sessions->whereDate('starts_at', '>=', $validated['from']);
                }
                if (isset($validated['to'])) {
                    $sessions->whereDate('starts_at', '<=', $validated['to']);
                }
            });
        $summary = (clone $query)
            ->join('scheduled_sessions', 'attendance_records.scheduled_session_id', '=', 'scheduled_sessions.id')
            ->select('scheduled_sessions.class_id')
            ->selectRaw("SUM(CASE WHEN attendance_records.status = 'present' THEN 1 ELSE 0 END) AS present_count")
            ->selectRaw("SUM(CASE WHEN attendance_records.status = 'late' THEN 1 ELSE 0 END) AS late_count")
            ->selectRaw("SUM(CASE WHEN attendance_records.status = 'absent' THEN 1 ELSE 0 END) AS absent_count")
            ->selectRaw("SUM(CASE WHEN attendance_records.status = 'excused' THEN 1 ELSE 0 END) AS excused_count")
            ->groupBy('scheduled_sessions.class_id')
            ->get()
            ->map(function ($row): array {
                $denominator = (int) $row->present_count + (int) $row->late_count + (int) $row->absent_count;

                return [
                    'class_id' => (int) $row->class_id,
                    'present' => (int) $row->present_count,
                    'late' => (int) $row->late_count,
                    'absent' => (int) $row->absent_count,
                    'excused' => (int) $row->excused_count,
                    'attendance_percentage' => $denominator === 0
                        ? null
                        : round(((int) $row->present_count + (int) $row->late_count) / $denominator * 100, 2),
                ];
            });
        $records = (clone $query)
            ->orderByDesc(ScheduledSession::query()
                ->select('starts_at')
                ->whereColumn('scheduled_sessions.id', 'attendance_records.scheduled_session_id'))
            ->orderByDesc('attendance_records.id')
            ->paginate($validated['per_page'] ?? 25)
            ->through(fn (AttendanceRecord $record): array => [
                'id' => $record->id,
                'status' => $record->status,
                'reason' => $record->reason,
                'date' => $record->session?->starts_at?->toDateString(),
                'session' => $record->session?->only(['id', 'title', 'starts_at', 'ends_at', 'status']),
                'class' => $record->session?->academicClass?->only(['id', 'code', 'name']),
                'course' => $record->session?->academicClass?->course?->only(['id', 'code', 'name']),
                'url' => route('api.v1.admin.scheduled-sessions.index', ['class_id' => $record->session?->class_id]),
            ]);

        return response()->json(['data' => ['by_class' => $summary, 'sessions' => $records]]);
    }

    public function payments(
        Request $request,
        Student $student,
        CampusAccess $campusAccess,
        InvoiceBalance $invoiceBalance,
    ): JsonResponse {
        $validated = $request->validate([
            'per_page' => ['sometimes', 'integer', 'in:25,50,100'],
        ]);
        $student = $this->findStudent($request, $student, $campusAccess);
        $invoices = Invoice::query()
            ->where('student_id', $student->id)
            ->with(['lines:id,invoice_id,description,amount'])
            ->whereNull('voided_at')
            ->latest('issued_at')
            ->paginate($validated['per_page'] ?? 25, ['*'], 'invoices_page');
        $payments = Payment::query()
            ->where('student_id', $student->id)
            ->with(['allocations.invoice:id,invoice_number'])
            ->where('status', 'completed')
            ->latest('received_at')
            ->paginate($validated['per_page'] ?? 25, ['*'], 'payments_page')
            ->through(fn (Payment $payment): array => [
                'id' => $payment->id,
                'receipt_number' => $payment->receipt_number,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'method' => $payment->method,
                'received_at' => $payment->received_at?->toIso8601String(),
                'url' => route('api.v1.admin.payments.index', ['student_id' => $student->id]),
                'allocations' => $payment->allocations->map(fn ($allocation): array => [
                    'invoice_id' => $allocation->invoice_id,
                    'invoice_number' => $allocation->invoice?->invoice_number,
                    'amount' => $allocation->amount,
                ]),
            ]);

        return response()->json([
            'data' => [
                'balances' => $invoiceBalance->amountsByCurrency(
                    $invoiceBalance->outstandingInvoices()->where('student_id', $student->id),
                ),
                'invoices' => $invoices,
                'payments' => $payments,
            ],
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
