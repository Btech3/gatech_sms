<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicClass;
use App\Models\AcademicSession;
use App\Models\Application;
use App\Models\AttendanceRecord;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\ScheduledSession;
use App\Models\Student;
use App\Models\User;
use App\Services\Authorization\CampusAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function show(Request $request, CampusAccess $campusAccess): JsonResponse
    {
        $today = now()->toDateString();
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $academicSession = AcademicSession::query()->where('is_current', true)->first();
        if ($academicSession === null) {
            return response()->json([
                'message' => 'Configure a current academic session before loading the dashboard.',
            ], 409);
        }
        $campusIds = $campusAccess->queryFor($actor)->select('campuses.id');
        $classScope = fn ($query) => $query
            ->whereHas('intake', fn ($intake) => $intake->where('academic_session_id', $academicSession->id))
            ->whereIn('campus_id', $campusIds);
        $studentScope = fn ($query) => $query
            ->where('status', 'active')
            ->whereIn('campus_id', $campusIds)
            ->whereHas('enrollments', fn ($enrollment) => $enrollment->whereHas(
                'intake',
                fn ($intake) => $intake->where('academic_session_id', $academicSession->id),
            ));
        $applicationScope = fn ($query) => $query
            ->whereHas('intake', fn ($intake) => $intake->where('academic_session_id', $academicSession->id))
            ->whereIn('campus_id', $campusIds);
        $invoiceScope = fn ($query) => $query
            ->whereHas('student', fn ($student) => $student
                ->whereIn('campus_id', $campusIds)
                ->whereHas('enrollments.intake', fn ($intake) => $intake->where('academic_session_id', $academicSession->id)));
        $sessionScope = fn ($query) => $query->whereHas('academicClass', $classScope);
        $paymentScope = fn ($query) => $query
            ->whereHas('student', fn ($student) => $student->whereIn('campus_id', $campusIds))
            ->whereHas('student.enrollments.intake', fn ($intake) => $intake->where('academic_session_id', $academicSession->id));

        $data = [
            'academic_session' => ['id' => $academicSession->id, 'name' => $academicSession->name],
            'home_role' => $actor->roles()->orderBy('roles.id')->value('roles.name'),
            'kpis' => [],
            'quick_actions' => $this->quickActions($actor),
        ];
        if ($actor->hasPermission('Students.View')) {
            $data['kpis']['active_students'] = Student::query()->where($studentScope)->count();
        }
        if ($actor->hasPermission('Classes.View')) {
            $data['kpis']['active_classes'] = AcademicClass::query()->where($classScope)->where('status', 'active')->count();
        }
        if ($actor->hasPermission('Admissions.View')) {
            $data['kpis']['pending_applications'] = Application::query()
                ->where($applicationScope)
                ->whereIn('status', [Application::STATUS_SUBMITTED, Application::STATUS_UNDER_REVIEW, Application::STATUS_INFO_REQUESTED])
                ->count();
            $data['recent_admissions'] = Application::query()
                ->where($applicationScope)
                ->where('status', Application::STATUS_ADMITTED)
                ->latest('decision_at')
                ->limit(5)
                ->get(['id', 'application_number', 'status', 'decision_at'])
                ->map(fn (Application $application) => [
                    'id' => $application->id,
                    'application_number' => $application->application_number,
                    'status' => $application->status,
                    'decision_at' => $application->decision_at?->toIso8601String(),
                ]);
        }
        if ($actor->hasPermission('Schedule.View')) {
            $data['today'] = [
                'sessions' => ScheduledSession::query()
                    ->where($sessionScope)
                    ->whereDate('starts_at', $today)
                    ->where('status', '!=', 'cancelled')
                    ->count(),
                'classes' => ScheduledSession::query()
                    ->where($sessionScope)
                    ->whereDate('starts_at', $today)
                    ->where('status', '!=', 'cancelled')
                    ->with('academicClass:id,code,name')
                    ->orderBy('starts_at')
                    ->limit(10)
                    ->get()
                    ->map(fn (ScheduledSession $session) => [
                        'id' => $session->id,
                        'title' => $session->title,
                        'class_code' => $session->academicClass?->code,
                        'class_name' => $session->academicClass?->name,
                        'starts_at' => $session->starts_at?->toIso8601String(),
                        'ends_at' => $session->ends_at?->toIso8601String(),
                    ]),
            ];
        }
        if ($actor->hasPermission('Attendance.Mark') || $actor->hasPermission('Attendance.View')) {
            $attendanceQuery = AttendanceRecord::query()->whereHas('session', $sessionScope);
            $data['attendance'] = [
                'present' => (clone $attendanceQuery)->where('status', 'present')->count(),
                'absent' => (clone $attendanceQuery)->where('status', 'absent')->count(),
                'late' => (clone $attendanceQuery)->where('status', 'late')->count(),
            ];
        }
        if ($actor->hasPermission('Payments.View')) {
            $invoiceQuery = Invoice::query()->where($invoiceScope);
            $data['kpis']['outstanding_invoices'] = (clone $invoiceQuery)->whereIn('status', ['issued', 'partial'])->count();
            $data['payments'] = [
                'received_total' => (float) Payment::query()->where($paymentScope)->where('status', 'completed')->sum('amount'),
                'outstanding_total' => (float) (clone $invoiceQuery)
                    ->whereIn('status', ['issued', 'partial'])
                    ->selectRaw('COALESCE(SUM(total_amount - paid_amount), 0) as balance')
                    ->value('balance'),
            ];
        }

        return response()->json(['data' => $data]);
    }

    private function quickActions(?User $user): array
    {
        $actions = [];
        if ($user instanceof User) {
            if ($user->hasPermission('Classes.Create')) {
                $actions[] = ['key' => 'create_class', 'label' => 'Create class', 'permission' => 'Classes.Create'];
            }
            if ($user->hasPermission('Admissions.Create')) {
                $actions[] = ['key' => 'create_application', 'label' => 'Create application', 'permission' => 'Admissions.Create'];
            }
            if ($user->hasPermission('Enrollment.Create')) {
                $actions[] = ['key' => 'enroll_student', 'label' => 'Enroll student', 'permission' => 'Enrollment.Create'];
            }
            if ($user->hasPermission('Payments.Record')) {
                $actions[] = ['key' => 'record_payment', 'label' => 'Record payment', 'permission' => 'Payments.Record'];
            }
        }

        return $actions;
    }
}
