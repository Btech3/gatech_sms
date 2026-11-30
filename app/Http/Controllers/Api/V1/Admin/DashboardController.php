<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicClass;
use App\Models\Application;
use App\Models\AttendanceRecord;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $today = now()->toDateString();

        return response()->json([
            'data' => [
                'kpis' => [
                    'active_students' => DB::table('students')->where('status', 'active')->count(),
                    'active_classes' => AcademicClass::query()->where('status', 'active')->count(),
                    'pending_applications' => Application::query()->whereIn('status', [Application::STATUS_SUBMITTED, Application::STATUS_UNDER_REVIEW, Application::STATUS_INFO_REQUESTED])->count(),
                    'outstanding_invoices' => Invoice::query()->whereIn('status', ['issued', 'partial'])->count(),
                ],
                'today' => [
                    'sessions' => \App\Models\ScheduledSession::query()
                        ->whereDate('starts_at', $today)
                        ->where('status', '!=', 'cancelled')
                        ->count(),
                ],
                'attendance' => [
                    'present' => AttendanceRecord::query()->where('status', 'present')->count(),
                    'absent' => AttendanceRecord::query()->where('status', 'absent')->count(),
                    'late' => AttendanceRecord::query()->where('status', 'late')->count(),
                ],
                'recent_admissions' => Application::query()
                    ->where('status', Application::STATUS_ADMITTED)
                    ->latest('decision_at')
                    ->limit(5)
                    ->get(['id', 'application_number', 'status', 'decision_at'])
                    ->map(fn (Application $application) => [
                        'id' => $application->id,
                        'application_number' => $application->application_number,
                        'status' => $application->status,
                        'decision_at' => $application->decision_at?->toIso8601String(),
                    ]),
                'payments' => [
                    'received_total' => (float) Payment::query()->where('status', 'completed')->sum('amount'),
                    'outstanding_total' => (float) Invoice::query()->whereIn('status', ['issued', 'partial'])->get()->sum(fn (Invoice $invoice) => (float) $invoice->total_amount - (float) $invoice->paid_amount),
                ],
                'quick_actions' => $this->quickActions($request->user()),
            ],
        ]);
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
