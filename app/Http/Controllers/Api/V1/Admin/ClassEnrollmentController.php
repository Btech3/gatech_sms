<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicClass;
use App\Models\ClassEnrollment;
use App\Models\ClassEnrollmentHistory;
use App\Models\Enrollment;
use App\Models\Invoice;
use App\Models\Student;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\CampusAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
            if (! in_array($academicClass->status, ['upcoming', 'active'], true)) {
                throw ValidationException::withMessages(['class_id' => ['Enrollment is only allowed for upcoming or active classes.']]);
            }
            if ((int) $student->campus_id !== (int) $academicClass->campus_id) {
                throw ValidationException::withMessages(['student_id' => ['The student belongs to a different campus.']]);
            }
            if (! Enrollment::query()
                ->where('student_id', $student->id)
                ->where('course_id', $academicClass->course_id)
                ->where('intake_id', $academicClass->intake_id)
                ->where('status', 'active')
                ->exists()) {
                throw ValidationException::withMessages(['student_id' => ['The student must be actively admitted to this course and intake before class enrollment.']]);
            }
            if (ClassEnrollment::query()->where('class_id', $academicClass->id)->where('student_id', $student->id)->whereIn('status', ['enrolled', 'completed'])->exists()) {
                throw ValidationException::withMessages(['student_id' => ['The student is already enrolled in this class.']]);
            }
            $activeCount = ClassEnrollment::query()->where('class_id', $academicClass->id)->where('status', 'enrolled')->lockForUpdate()->count();
            if ($activeCount >= $academicClass->capacity) {
                throw ValidationException::withMessages(['class_id' => ['The class is full. No seat is available.']]);
            }
            $unmetHardPrerequisites = DB::table('course_prerequisites')
                ->where('course_id', $academicClass->course_id)
                ->where('severity', 'hard')
                ->whereNotNull('prerequisite_course_id')
                ->whereNotIn('prerequisite_course_id', function ($query) use ($student): void {
                    $query->select('course_id')
                        ->from('enrollments')
                        ->where('student_id', $student->id)
                        ->where('status', 'completed');
                })
                ->exists();
            if ($unmetHardPrerequisites) {
                throw ValidationException::withMessages(['student_id' => ['The student has not completed a required prerequisite course.']]);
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
            $softPrerequisiteWarning = DB::table('course_prerequisites')
                ->where('course_id', $academicClass->course_id)
                ->where('severity', 'soft')
                ->whereNotNull('prerequisite_course_id')
                ->whereNotIn('prerequisite_course_id', function ($query) use ($student): void {
                    $query->select('course_id')
                        ->from('enrollments')
                        ->where('student_id', $student->id)
                        ->where('status', 'completed');
                })
                ->exists();

            return ['enrollment' => $enrollment, 'invoice' => $invoice, 'soft_prerequisite_warning' => $softPrerequisiteWarning];
        });

        return response()->json([
            'data' => $result['enrollment'],
            'invoice' => $result['invoice'] ? ['id' => $result['invoice']->id, 'invoice_number' => $result['invoice']->invoice_number] : null,
            'warnings' => $result['soft_prerequisite_warning'] ? ['A recommended prerequisite has not been completed.'] : [],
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
            } catch (ValidationException $exception) {
                $failed[] = [
                    'student_id' => $studentId,
                    'errors' => $exception->errors(),
                ];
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
            'expected_fee_difference' => ['required_if:confirm_fee_difference,true', 'numeric', 'decimal:0,2', 'min:0'],
        ]);
        $actor = $this->actor($request);
        $result = DB::transaction(function () use ($validated, $enrollment, $actor, $campusAccess, $auditLogger, $request): array {
            $sourceEnrollment = ClassEnrollment::query()->whereKey($enrollment->id)->lockForUpdate()->firstOrFail();
            $source = AcademicClass::query()->whereKey($enrollment->class_id)->lockForUpdate()->firstOrFail();
            $target = AcademicClass::query()->whereKey($validated['target_class_id'])->lockForUpdate()->firstOrFail();
            if (! $actor->isBootstrapAdministrator()) {
                $campusAccess->findFor($actor, $source->campus_id);
                $campusAccess->findFor($actor, $target->campus_id);
            }
            if ($sourceEnrollment->status !== 'enrolled') {
                throw ValidationException::withMessages(['enrollment' => ['Only an enrolled student can be transferred.']]);
            }
            $student = Student::query()->whereKey($sourceEnrollment->student_id)->lockForUpdate()->firstOrFail();
            if (! $actor->isBootstrapAdministrator() && $student->campus_id === null) {
                abort(404);
            }
            if ($student->campus_id !== null && (int) $student->campus_id !== (int) $target->campus_id) {
                throw ValidationException::withMessages(['target_class_id' => ['The student and target class must be in the same campus.']]);
            }
            if ($source->status === 'completed') {
                throw ValidationException::withMessages(['source_class' => ['A student cannot be transferred from a completed class.']]);
            }
            if (! in_array($target->status, ['upcoming', 'active'], true)) {
                throw ValidationException::withMessages(['target_class_id' => ['The target class is not open for enrollment.']]);
            }
            if (! Enrollment::query()
                ->where('student_id', $student->id)
                ->where('course_id', $target->course_id)
                ->where('intake_id', $target->intake_id)
                ->where('status', 'active')
                ->exists()) {
                throw ValidationException::withMessages(['target_class_id' => ['The student must be actively admitted to the target course and intake.']]);
            }
            $targetCount = $target->enrollments()->where('status', 'enrolled')->lockForUpdate()->count();
            if ($targetCount >= $target->capacity) {
                throw ValidationException::withMessages(['target_class_id' => ['The target class is full.']]);
            }
            if (ClassEnrollment::query()->where('class_id', $target->id)->where('student_id', $sourceEnrollment->student_id)->whereIn('status', ['enrolled', 'completed'])->exists()) {
                throw ValidationException::withMessages(['target_class_id' => ['The student is already enrolled in the target class.']]);
            }

            $feePreview = $this->transferFeePreview($source, $target, $sourceEnrollment);
            if ($feePreview !== null) {
                if ($feePreview['manual_review_required']) {
                    return ['confirmation_required' => true, 'fee_preview' => $this->feePreviewResponse($feePreview)];
                }

                if ($feePreview['difference_cents'] < 0) {
                    $feePreview['manual_review_required'] = true;
                    $feePreview['message'] = 'A lower target fee requires a finance-approved credit or refund before transfer.';

                    return ['confirmation_required' => true, 'fee_preview' => $this->feePreviewResponse($feePreview)];
                }

                if ($feePreview['difference_cents'] > 0) {
                    if (! ($validated['confirm_fee_difference'] ?? false)) {
                        $feePreview['message'] = 'Confirm the displayed positive fee difference before transferring.';

                        return ['confirmation_required' => true, 'fee_preview' => $this->feePreviewResponse($feePreview)];
                    }

                    if ($this->amountInCents($validated['expected_fee_difference']) !== $feePreview['difference_cents']) {
                        $feePreview['message'] = 'The fee difference changed. Review and confirm the current amount.';

                        return ['confirmation_required' => true, 'fee_preview' => $this->feePreviewResponse($feePreview)];
                    }

                    if (! $feePreview['invoice_generation_enabled']) {
                        $feePreview['message'] = 'Invoice generation is disabled. Enable it or resolve the fee difference manually.';

                        return ['confirmation_required' => true, 'fee_preview' => $this->feePreviewResponse($feePreview)];
                    }

                    abort_unless($actor->hasPermission('Invoices.Create'), 403);
                }
            }

            $before = $sourceEnrollment->status;
            $sourceEnrollment->update(['status' => 'transferred', 'reason' => $validated['reason']]);
            ClassEnrollmentHistory::query()->create([
                'class_enrollment_id' => $sourceEnrollment->id,
                'action' => 'transferred',
                'from_status' => $before,
                'to_status' => 'transferred',
                'reason' => $validated['reason'],
                'changed_by' => $actor->id,
            ]);
            $targetEnrollment = ClassEnrollment::query()->create([
                'class_id' => $target->id,
                'student_id' => $sourceEnrollment->student_id,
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
            $invoice = null;
            if ($feePreview !== null && $feePreview['difference_cents'] > 0) {
                $invoice = $this->createTransferDifferenceInvoice(
                    $target,
                    $student,
                    $targetEnrollment,
                    $actor,
                    $feePreview['target_fee_version_id'],
                    $feePreview['currency'],
                    $feePreview['difference_cents'],
                );
            }
            $futureTargetSessions = DB::table('scheduled_sessions')
                ->where('class_id', $target->id)
                ->where('status', 'scheduled')
                ->where('starts_at', '>=', now())
                ->count();
            $auditLogger->record(
                $actor,
                'Enrollment',
                'transferred',
                'class_enrollment',
                $sourceEnrollment->id,
                beforeValues: ['class_id' => $source->id],
                afterValues: [
                    'class_id' => $target->id,
                    'fee_difference' => $feePreview['fee_difference'] ?? '0.00',
                    'invoice_id' => $invoice?->id,
                ],
                request: $request,
            );

            return [
                'confirmation_required' => false,
                'enrollment' => $targetEnrollment,
                'invoice' => $invoice,
                'future_target_sessions' => $futureTargetSessions,
            ];
        });

        if ($result['confirmation_required']) {
            return response()->json([
                'message' => $result['fee_preview']['message'] ?? 'Finance review is required before this transfer.',
                'data' => $result['fee_preview'],
            ], 409);
        }

        return response()->json([
            'data' => $result['enrollment'],
            'invoice' => $result['invoice'] ? [
                'id' => $result['invoice']->id,
                'invoice_number' => $result['invoice']->invoice_number,
                'total_amount' => $result['invoice']->total_amount,
                'currency' => $result['invoice']->currency,
            ] : null,
            'schedule' => [
                'future_target_sessions' => $result['future_target_sessions'],
            ],
        ]);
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

        DB::transaction(function () use ($validated, $academicClass, $enrollment, $actor, $auditLogger, $request): void {
            AcademicClass::query()->whereKey($academicClass->id)->lockForUpdate()->firstOrFail();
            $lockedEnrollment = ClassEnrollment::query()->whereKey($enrollment->id)->lockForUpdate()->firstOrFail();
            if ($lockedEnrollment->status !== 'enrolled') {
                throw ValidationException::withMessages(['enrollment' => ['Only an enrolled student can be withdrawn.']]);
            }
            $before = $lockedEnrollment->status;
            $lockedEnrollment->update([
                'status' => 'withdrawn',
                'reason' => $validated['reason_detail'] ?? $validated['reason'],
                'effective_on' => $validated['effective_on'],
                'withdrawn_by' => $actor->id,
            ]);
            ClassEnrollmentHistory::query()->create([
                'class_enrollment_id' => $lockedEnrollment->id,
                'action' => 'withdrawn',
                'from_status' => $before,
                'to_status' => 'withdrawn',
                'reason' => $validated['reason_detail'] ?? $validated['reason'],
                'changed_by' => $actor->id,
            ]);
            $auditLogger->record($actor, 'Enrollment', 'withdrawn', 'class_enrollment', $lockedEnrollment->id, beforeValues: ['status' => $before], afterValues: ['status' => 'withdrawn', 'reason' => $validated['reason_detail'] ?? $validated['reason'], 'effective_on' => $validated['effective_on']], request: $request);
        });

        return response()->json(['data' => $enrollment->refresh()]);
    }

    private function maybeCreateInvoice(AcademicClass $academicClass, Student $student, ClassEnrollment $enrollment, User $actor): ?Invoice
    {
        if (! $this->invoiceGenerationEnabled()) {
            return null;
        }

        $feeQuote = $this->feeQuote($academicClass);
        if ($feeQuote === null) {
            return null;
        }

        $invoice = Invoice::query()->create([
            'invoice_number' => 'INV-'.now()->format('Y').'-'.Str::upper((string) Str::ulid()),
            'student_id' => $student->id,
            'class_enrollment_id' => $enrollment->id,
            'class_id' => $academicClass->id,
            'fee_version_id' => $feeQuote['fee_version_id'],
            'currency' => $feeQuote['currency'],
            'total_amount' => $feeQuote['total_amount'],
            'paid_amount' => 0,
            'status' => 'issued',
            'issued_at' => now(),
            'created_by' => $actor->id,
        ]);
        foreach ($feeQuote['lines'] as $line) {
            $invoice->lines()->create([
                'description' => $line['name'],
                'amount' => $line['amount'],
            ]);
        }

        return $invoice;
    }

    /**
     * @return array{fee_version_id: int|null, currency: string, total_amount: string, total_cents: int, lines: list<array{name: string, amount: string}>}|null
     */
    private function feeQuote(AcademicClass $academicClass): ?array
    {
        $feeVersionId = DB::table('course_fee_versions')
            ->where('course_id', $academicClass->course_id)
            ->where(fn ($query) => $query->whereNull('intake_id')->orWhere('intake_id', $academicClass->intake_id))
            ->orderByRaw('CASE WHEN intake_id IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('version')
            ->value('id');
        if ($feeVersionId === null) {
            $course = $academicClass->course()->first(['fee_amount', 'currency']);
            $legacyFee = $course ? $this->amountInCents($course->fee_amount) : 0;
            if ($legacyFee <= 0) {
                return null;
            }
            $currency = (string) $course->currency;
            $lines = [['name' => 'Tuition', 'amount' => $this->centsToAmount($legacyFee)]];
        } else {
            $feeVersion = DB::table('course_fee_versions')->where('id', $feeVersionId)->first();
            $currency = (string) $feeVersion->currency;
            $lines = DB::table('course_fee_components')
                ->where('fee_version_id', $feeVersionId)
                ->where('is_mandatory', true)
                ->get(['name', 'amount'])
                ->map(fn (object $line): array => [
                    'name' => (string) $line->name,
                    'amount' => number_format((float) $line->amount, 2, '.', ''),
                ])
                ->all();
        }
        $totalCents = array_sum(array_map(fn (array $line): int => $this->amountInCents($line['amount']), $lines));
        if ($totalCents <= 0) {
            return null;
        }

        return [
            'fee_version_id' => $feeVersionId === null ? null : (int) $feeVersionId,
            'currency' => $currency,
            'total_amount' => $this->centsToAmount($totalCents),
            'total_cents' => $totalCents,
            'lines' => $lines,
        ];
    }

    /**
     * @return array{source_amount: string|null, target_amount: string|null, difference_cents: int, fee_difference: string, currency: string|null, target_fee_version_id: int|null, invoice_generation_enabled: bool, manual_review_required: bool, reason?: string}|null
     */
    private function transferFeePreview(AcademicClass $source, AcademicClass $target, ClassEnrollment $enrollment): ?array
    {
        $sourceInvoices = Invoice::query()
            ->where(function ($query) use ($enrollment, $source): void {
                $query->where('class_enrollment_id', $enrollment->id)
                    ->orWhere(function ($query) use ($enrollment, $source): void {
                        $query->whereNull('class_enrollment_id')
                            ->where('class_id', $source->id)
                            ->where('student_id', $enrollment->student_id);
                    });
            })
            ->whereNull('voided_at')
            ->get(['currency', 'total_amount']);
        $invoiceGenerationEnabled = $this->invoiceGenerationEnabled();
        if ($sourceInvoices->isEmpty() && ! $invoiceGenerationEnabled) {
            return null;
        }

        $targetQuote = $this->feeQuote($target);
        $sourceQuote = $sourceInvoices->isEmpty() ? $this->feeQuote($source) : null;
        if ($sourceInvoices->isNotEmpty()) {
            $sourceCurrencies = $sourceInvoices->pluck('currency')->unique();
            if ($sourceCurrencies->count() !== 1) {
                return $this->manualFeeReviewPreview('Source invoices use multiple currencies.', $invoiceGenerationEnabled);
            }
            $sourceCurrency = (string) $sourceCurrencies->first();
            $sourceAmountCents = $sourceInvoices->sum(fn (Invoice $invoice): int => $this->amountInCents($invoice->total_amount));
        } elseif ($sourceQuote !== null) {
            $sourceCurrency = $sourceQuote['currency'];
            $sourceAmountCents = $sourceQuote['total_cents'];
        } elseif ($targetQuote === null) {
            return null;
        } else {
            return $this->manualFeeReviewPreview('The source fee baseline is unavailable.', $invoiceGenerationEnabled);
        }

        if ($targetQuote === null) {
            return $this->manualFeeReviewPreview('The target fee is not configured.', $invoiceGenerationEnabled, $sourceCurrency, $sourceAmountCents);
        }
        if ($targetQuote['currency'] !== $sourceCurrency) {
            return $this->manualFeeReviewPreview('Source and target fees use different currencies.', $invoiceGenerationEnabled, $sourceCurrency, $sourceAmountCents, $targetQuote);
        }

        $differenceCents = $targetQuote['total_cents'] - $sourceAmountCents;

        return [
            'source_amount' => $this->centsToAmount($sourceAmountCents),
            'target_amount' => $targetQuote['total_amount'],
            'difference_cents' => $differenceCents,
            'fee_difference' => $this->centsToAmount($differenceCents),
            'currency' => $sourceCurrency,
            'target_fee_version_id' => $targetQuote['fee_version_id'],
            'invoice_generation_enabled' => $invoiceGenerationEnabled,
            'manual_review_required' => false,
        ];
    }

    /**
     * @return array{source_amount: string|null, target_amount: string|null, difference_cents: int, fee_difference: string|null, currency: string|null, target_fee_version_id: int|null, invoice_generation_enabled: bool, manual_review_required: true, reason: string}
     */
    private function manualFeeReviewPreview(
        string $reason,
        bool $invoiceGenerationEnabled,
        ?string $sourceCurrency = null,
        ?int $sourceAmountCents = null,
        ?array $targetQuote = null,
    ): array {
        return [
            'source_amount' => $sourceAmountCents === null ? null : $this->centsToAmount($sourceAmountCents),
            'target_amount' => $targetQuote['total_amount'] ?? null,
            'difference_cents' => 0,
            'fee_difference' => null,
            'currency' => $sourceCurrency ?? $targetQuote['currency'] ?? null,
            'target_fee_version_id' => $targetQuote['fee_version_id'] ?? null,
            'invoice_generation_enabled' => $invoiceGenerationEnabled,
            'manual_review_required' => true,
            'reason' => $reason,
        ];
    }

    private function createTransferDifferenceInvoice(
        AcademicClass $academicClass,
        Student $student,
        ClassEnrollment $enrollment,
        User $actor,
        ?int $feeVersionId,
        string $currency,
        int $differenceCents,
    ): Invoice {
        $amount = $this->centsToAmount($differenceCents);
        $invoice = Invoice::query()->create([
            'invoice_number' => 'INV-'.now()->format('Y').'-'.Str::upper((string) Str::ulid()),
            'student_id' => $student->id,
            'class_enrollment_id' => $enrollment->id,
            'class_id' => $academicClass->id,
            'fee_version_id' => $feeVersionId,
            'currency' => $currency,
            'total_amount' => $amount,
            'paid_amount' => 0,
            'status' => 'issued',
            'issued_at' => now(),
            'created_by' => $actor->id,
        ]);
        $invoice->lines()->create([
            'description' => 'Class transfer fee difference',
            'amount' => $amount,
        ]);

        return $invoice;
    }

    private function invoiceGenerationEnabled(): bool
    {
        $setting = DB::table('system_settings')->where('key', 'enrollment.generate_invoice')->value('value');

        return $setting !== null && filter_var(json_decode((string) $setting, true), FILTER_VALIDATE_BOOLEAN);
    }

    private function amountInCents(string|int|float $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private function centsToAmount(int $amount): string
    {
        return number_format($amount / 100, 2, '.', '');
    }

    /**
     * @param  array<string, mixed>  $feePreview
     * @return array<string, mixed>
     */
    private function feePreviewResponse(array $feePreview): array
    {
        unset($feePreview['difference_cents']);

        return $feePreview;
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
