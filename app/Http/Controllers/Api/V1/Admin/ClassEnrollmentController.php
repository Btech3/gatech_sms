<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicClass;
use App\Models\ClassEnrollment;
use App\Models\ClassEnrollmentHistory;
use App\Models\Invoice;
use App\Models\Student;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\CampusAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ClassEnrollmentController extends Controller
{
    public function store(Request $request, CampusAccess $campusAccess, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'class_id' => ['required', 'integer', 'exists:classes,id'],
            'student_id' => ['required', 'integer', 'exists:students,id'],
        ]);
        $actor = $this->actor($request);
        $result = DB::transaction(function () use ($validated, $actor, $campusAccess, $auditLogger, $request): array {
            $academicClass = AcademicClass::query()->whereKey($validated['class_id'])->lockForUpdate()->firstOrFail();
            $student = Student::query()->whereKey($validated['student_id'])->lockForUpdate()->firstOrFail();
            if (! $actor->isBootstrapAdministrator()) {
                $campusAccess->findFor($actor, $academicClass->campus_id);
            }
            if ($student->status !== 'active') {
                throw ValidationException::withMessages(['student_id' => ['Only active students can be enrolled.']]);
            }
            if (! in_array($academicClass->status, ['draft', 'upcoming', 'active'], true)) {
                throw ValidationException::withMessages(['class_id' => ['Enrollment is only allowed for draft, upcoming or active classes.']]);
            }
            if (ClassEnrollment::query()->where('class_id', $academicClass->id)->where('student_id', $student->id)->whereIn('status', ['enrolled', 'completed'])->exists()) {
                throw ValidationException::withMessages(['student_id' => ['The student is already enrolled in this class.']]);
            }
            $activeCount = ClassEnrollment::query()->where('class_id', $academicClass->id)->where('status', 'enrolled')->lockForUpdate()->count();
            if ($activeCount >= $academicClass->capacity) {
                throw ValidationException::withMessages(['class_id' => ['The class is full. No seat is available.']]);
            }

            $enrollment = ClassEnrollment::query()->create([
                'class_id' => $academicClass->id,
                'student_id' => $student->id,
                'status' => 'enrolled',
                'effective_on' => now()->toDateString(),
            ]);
            ClassEnrollmentHistory::query()->create([
                'class_enrollment_id' => $enrollment->id,
                'action' => 'enrolled',
                'to_status' => 'enrolled',
                'changed_by' => $actor->id,
            ]);
            $invoice = $this->maybeCreateInvoice($academicClass, $student, $enrollment, $actor);
            $auditLogger->record($actor, 'Enrollment', 'enrolled', 'class_enrollment', $enrollment->id, afterValues: ['class_id' => $academicClass->id, 'student_id' => $student->id, 'invoice_id' => $invoice?->id], request: $request);

            return ['enrollment' => $enrollment, 'invoice' => $invoice];
        });

        return response()->json([
            'data' => $result['enrollment'],
            'invoice' => $result['invoice'] ? ['id' => $result['invoice']->id, 'invoice_number' => $result['invoice']->invoice_number] : null,
        ], 201);
    }

    public function bulk(Request $request, CampusAccess $campusAccess, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'class_id' => ['required', 'integer', 'exists:classes,id'],
            'student_ids' => ['required', 'array', 'min:1'],
            'student_ids.*' => ['required', 'integer', 'exists:students,id'],
        ]);
        $academicClass = AcademicClass::query()->whereKey($validated['class_id'])->lockForUpdate()->firstOrFail();
        $actor = $this->actor($request);
        if (! $actor->isBootstrapAdministrator()) {
            $campusAccess->findFor($actor, $academicClass->campus_id);
        }
        $remaining = $academicClass->capacity - $academicClass->enrollments()->where('status', 'enrolled')->count();
        if (count(array_unique($validated['student_ids'])) > $remaining) {
            throw ValidationException::withMessages(['student_ids' => ['The selection exceeds remaining capacity. Allocate only the first '.$remaining.' student(s).']]);
        }

        $successful = [];
        $failed = [];
        foreach (array_unique($validated['student_ids']) as $studentId) {
            try {
                $innerRequest = Request::create('/api/v1/admin/class-enrollments', 'POST', [
                    'class_id' => $academicClass->id,
                    'student_id' => $studentId,
                ]);
                $innerRequest->setUserResolver($request->getUserResolver());
                $this->store($innerRequest, $campusAccess, $auditLogger);
                $successful[] = $studentId;
            } catch (\Throwable $exception) {
                $failed[] = ['student_id' => $studentId, 'message' => $exception->getMessage()];
            }
        }

        return response()->json([
            'data' => [
                'successful' => $successful,
                'failed' => $failed,
            ],
        ]);
    }

    public function transfer(Request $request, ClassEnrollment $enrollment, CampusAccess $campusAccess, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'target_class_id' => ['required', 'integer', 'exists:classes,id'],
            'reason' => ['required', 'string', 'max:1000'],
            'confirm_fee_difference' => ['sometimes', 'boolean'],
        ]);
        $actor = $this->actor($request);
        $result = DB::transaction(function () use ($validated, $enrollment, $actor, $campusAccess, $auditLogger, $request): array {
            $source = AcademicClass::query()->whereKey($enrollment->class_id)->lockForUpdate()->firstOrFail();
            $target = AcademicClass::query()->whereKey($validated['target_class_id'])->lockForUpdate()->firstOrFail();
            if (! $actor->isBootstrapAdministrator()) {
                $campusAccess->findFor($actor, $source->campus_id);
                $campusAccess->findFor($actor, $target->campus_id);
            }
            if ($enrollment->status !== 'enrolled') {
                throw ValidationException::withMessages(['enrollment' => ['Only an enrolled student can be transferred.']]);
            }
            if ($source->status === 'completed') {
                throw ValidationException::withMessages(['source_class' => ['A student cannot be transferred from a completed class.']]);
            }
            $targetCount = $target->enrollments()->where('status', 'enrolled')->lockForUpdate()->count();
            if ($targetCount >= $target->capacity) {
                throw ValidationException::withMessages(['target_class_id' => ['The target class is full.']]);
            }
            if (ClassEnrollment::query()->where('class_id', $target->id)->where('student_id', $enrollment->student_id)->whereIn('status', ['enrolled', 'completed'])->exists()) {
                throw ValidationException::withMessages(['target_class_id' => ['The student is already enrolled in the target class.']]);
            }

            $before = $enrollment->status;
            $enrollment->update(['status' => 'transferred', 'reason' => $validated['reason']]);
            ClassEnrollmentHistory::query()->create([
                'class_enrollment_id' => $enrollment->id,
                'action' => 'transferred',
                'from_status' => $before,
                'to_status' => 'transferred',
                'reason' => $validated['reason'],
                'changed_by' => $actor->id,
            ]);
            $targetEnrollment = ClassEnrollment::query()->create([
                'class_id' => $target->id,
                'student_id' => $enrollment->student_id,
                'status' => 'enrolled',
                'effective_on' => now()->toDateString(),
            ]);
            ClassEnrollmentHistory::query()->create([
                'class_enrollment_id' => $targetEnrollment->id,
                'action' => 'transferred',
                'to_status' => 'enrolled',
                'reason' => $validated['reason'],
                'changed_by' => $actor->id,
            ]);
            $auditLogger->record($actor, 'Enrollment', 'transferred', 'class_enrollment', $enrollment->id, beforeValues: ['class_id' => $source->id], afterValues: ['class_id' => $target->id], request: $request);

            return $targetEnrollment;
        });

        return response()->json(['data' => $result]);
    }

    public function withdraw(Request $request, ClassEnrollment $enrollment, CampusAccess $campusAccess, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'in:financial,relocation,personal,dismissal,other'],
            'reason_detail' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'effective_on' => ['required', 'date'],
        ]);
        $actor = $this->actor($request);
        $academicClass = AcademicClass::query()->whereKey($enrollment->class_id)->firstOrFail();
        if (! $actor->isBootstrapAdministrator()) {
            $campusAccess->findFor($actor, $academicClass->campus_id);
        }
        if ($enrollment->status !== 'enrolled') {
            throw ValidationException::withMessages(['enrollment' => ['Only an enrolled student can be withdrawn.']]);
        }

        DB::transaction(function () use ($validated, $enrollment, $actor, $auditLogger, $request): void {
            $before = $enrollment->status;
            $enrollment->update([
                'status' => 'withdrawn',
                'reason' => $validated['reason_detail'] ?? $validated['reason'],
                'effective_on' => $validated['effective_on'],
                'withdrawn_by' => $actor->id,
            ]);
            ClassEnrollmentHistory::query()->create([
                'class_enrollment_id' => $enrollment->id,
                'action' => 'withdrawn',
                'from_status' => $before,
                'to_status' => 'withdrawn',
                'reason' => $validated['reason_detail'] ?? $validated['reason'],
                'changed_by' => $actor->id,
            ]);
            $auditLogger->record($actor, 'Enrollment', 'withdrawn', 'class_enrollment', $enrollment->id, beforeValues: ['status' => $before], afterValues: ['status' => 'withdrawn', 'reason' => $validated['reason_detail'] ?? $validated['reason'], 'effective_on' => $validated['effective_on']], request: $request);
        });

        return response()->json(['data' => $enrollment->refresh()]);
    }

    private function maybeCreateInvoice(AcademicClass $academicClass, Student $student, ClassEnrollment $enrollment, User $actor): ?Invoice
    {
        $setting = DB::table('system_settings')->where('key', 'enrollment.generate_invoice')->value('value');
        $enabled = $setting === null ? true : filter_var(json_decode((string) $setting, true), FILTER_VALIDATE_BOOLEAN);
        if (! $enabled) {
            return null;
        }

        $feeVersionId = DB::table('course_fee_versions')
            ->where('course_id', $academicClass->course_id)
            ->where(fn ($query) => $query->whereNull('intake_id')->orWhere('intake_id', $academicClass->intake_id))
            ->orderByRaw('CASE WHEN intake_id IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('version')
            ->value('id');
        $lines = $feeVersionId === null ? [] : DB::table('course_fee_components')->where('fee_version_id', $feeVersionId)->get();
        $total = collect($lines)->sum(fn ($line) => (float) $line->amount);

        $invoice = Invoice::query()->create([
            'invoice_number' => 'INV-'.now()->format('Y').'-'.str_pad((string) (Invoice::query()->count() + 1), 6, '0', STR_PAD_LEFT),
            'student_id' => $student->id,
            'class_enrollment_id' => $enrollment->id,
            'class_id' => $academicClass->id,
            'fee_version_id' => $feeVersionId,
            'currency' => 'USD',
            'total_amount' => $total,
            'paid_amount' => 0,
            'status' => 'issued',
            'issued_at' => now(),
            'created_by' => $actor->id,
        ]);
        foreach ($lines as $line) {
            $invoice->lines()->create([
                'description' => $line->name,
                'amount' => $line->amount,
            ]);
        }

        return $invoice;
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
