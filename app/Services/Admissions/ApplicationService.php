<?php

namespace App\Services\Admissions;

use App\Models\AdmissionLetter;
use App\Models\Applicant;
use App\Models\Application;
use App\Models\ApplicationStatusHistory;
use App\Models\Enrollment;
use App\Models\Intake;
use App\Models\Invoice;
use App\Models\Student;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Finance\CourseFeeQuote;
use App\Services\Students\StudentNumberGenerator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ApplicationService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly StudentNumberGenerator $studentNumbers,
        private readonly CourseFeeQuote $feeQuotes,
    ) {}

    public function create(
        User $actor,
        Intake $intake,
        array $attributes,
        Request $request,
        ?array $publicMetadata = null,
    ): Application {
        $courseId = $attributes['course_id'] ?? $intake->course_id;
        if ($courseId === null) {
            throw ValidationException::withMessages([
                'course_id' => ['A course is required for admission applications.'],
            ]);
        }

        if (! $intake->is_active
            || now()->lt($intake->applications_open_at)
            || now()->gt($intake->applications_close_at)) {
            throw ValidationException::withMessages([
                'intake_id' => ['The selected intake is not accepting applications at this time.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $intake, $attributes, $request, $publicMetadata): Application {
            $existing = Applicant::query()
                ->where('email', $attributes['email'])
                ->withCount('applications')
                ->first();

            if ($existing !== null && $existing->applications_count > 0) {
                // Duplicate application warnings are returned by the API, not silently merged.
                $this->auditLogger->record(
                    $actor,
                    'Admissions',
                    'duplicate_application_warning',
                    'applicant',
                    $existing->id,
                    afterValues: ['email' => $existing->email, 'intake_id' => $intake->id],
                    request: $request,
                );
            }

            $applicant = Applicant::query()->firstOrCreate(
                ['email' => $attributes['email']],
                [
                    'first_name' => $attributes['first_name'],
                    'last_name' => $attributes['last_name'],
                    'phone' => $attributes['phone'] ?? null,
                    'date_of_birth' => $attributes['date_of_birth'] ?? null,
                    'guardian_name' => $attributes['guardian_name'] ?? null,
                    'guardian_phone' => $attributes['guardian_phone'] ?? null,
                    'campus_id' => $intake->campus_id,
                ],
            );

            $application = Application::query()->create([
                'application_number' => $this->nextApplicationNumber(),
                'applicant_id' => $applicant->id,
                'intake_id' => $intake->id,
                'campus_id' => $intake->campus_id,
                'course_id' => $attributes['course_id'] ?? $intake->course_id,
                'previous_qualification' => $attributes['previous_qualification'] ?? null,
                'status' => ($attributes['submit'] ?? false)
                    ? Application::STATUS_SUBMITTED
                    : Application::STATUS_DRAFT,
                'submitted_at' => ($attributes['submit'] ?? false) ? now() : null,
            ] + ($publicMetadata ?? []));

            $this->recordStatus(
                $application,
                null,
                $application->status,
                $actor,
                'Application created',
                $request,
            );

            $this->auditLogger->record(
                $actor,
                'Admissions',
                'application_created',
                'application',
                $application->id,
                afterValues: [
                    'application_number' => $application->application_number,
                    'status' => $application->status,
                    'intake_id' => $intake->id,
                ],
                request: $request,
            );

            return $application;
        });
    }

    /**
     * @return array{application: Application, verification_token: string}
     */
    public function createPublic(
        User $actor,
        Intake $intake,
        array $attributes,
        Request $request,
        string $privacyNoticeVersion,
    ): array {
        if (
            $intake->course_id !== null
            && isset($attributes['course_id'])
            && (int) $attributes['course_id'] !== $intake->course_id
        ) {
            throw ValidationException::withMessages([
                'course_id' => ['The selected course does not match the selected intake.'],
            ]);
        }

        $verificationToken = Str::random(64);
        $application = $this->create(
            $actor,
            $intake,
            [...$attributes, 'submit' => true],
            $request,
            [
                'public_reference' => Str::random(32),
                'public_email_verification_token_hash' => hash('sha256', $verificationToken),
                'public_email_verification_expires_at' => now()->addHours(24),
                'public_privacy_consent_at' => now(),
                'public_privacy_notice_version' => $privacyNoticeVersion,
            ],
        );

        return [
            'application' => $application,
            'verification_token' => $verificationToken,
        ];
    }

    public function verifyPublicEmail(Application $application, string $token, Request $request): void
    {
        DB::transaction(function () use ($application, $token, $request): void {
            $application = Application::query()
                ->whereKey($application->id)
                ->lockForUpdate()
                ->firstOrFail();
            $tokenHash = $application->public_email_verification_token_hash;
            $expiresAt = $application->public_email_verification_expires_at;

            if (
                $application->public_email_verified_at !== null
                || ! is_string($tokenHash)
                || ! hash_equals($tokenHash, hash('sha256', $token))
                || $expiresAt === null
                || $expiresAt->isPast()
            ) {
                throw ValidationException::withMessages([
                    'token' => ['The email verification link is invalid, expired, or has already been used.'],
                ]);
            }

            $application->forceFill([
                'public_email_verified_at' => now(),
                'public_email_verification_token_hash' => null,
                'public_email_verification_expires_at' => null,
            ])->save();

            $this->auditLogger->record(
                null,
                'Admissions',
                'public_application_email_verified',
                'application',
                $application->id,
                afterValues: ['email_verified' => true],
                request: $request,
            );
        });
    }

    public function changeStatus(
        Application $application,
        string $toStatus,
        User $actor,
        ?string $notes,
        Request $request,
    ): Application {
        return DB::transaction(function () use ($application, $toStatus, $actor, $notes, $request): Application {
            $application = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            $fromStatus = $application->status;
            $allowed = [
                Application::STATUS_DRAFT => [Application::STATUS_SUBMITTED, Application::STATUS_WITHDRAWN],
                Application::STATUS_SUBMITTED => [
                    Application::STATUS_UNDER_REVIEW,
                    Application::STATUS_WITHDRAWN,
                    Application::STATUS_REJECTED,
                ],
                Application::STATUS_UNDER_REVIEW => [
                    Application::STATUS_INFO_REQUESTED,
                    Application::STATUS_ACCEPTED,
                    Application::STATUS_REJECTED,
                    Application::STATUS_WAITLISTED,
                    Application::STATUS_WITHDRAWN,
                ],
                Application::STATUS_INFO_REQUESTED => [
                    Application::STATUS_UNDER_REVIEW,
                    Application::STATUS_WITHDRAWN,
                    Application::STATUS_REJECTED,
                ],
                Application::STATUS_WAITLISTED => [
                    Application::STATUS_ACCEPTED,
                    Application::STATUS_REJECTED,
                    Application::STATUS_WITHDRAWN,
                ],
                Application::STATUS_ACCEPTED => [Application::STATUS_ADMITTED, Application::STATUS_WITHDRAWN],
                Application::STATUS_REJECTED => [Application::STATUS_UNDER_REVIEW],
                Application::STATUS_WITHDRAWN => [],
                Application::STATUS_ADMITTED => [],
            ];

            if (! in_array($toStatus, $allowed[$fromStatus] ?? [], true)) {
                abort(409, "A {$fromStatus} application cannot transition to {$toStatus}.");
            }

            $application->forceFill([
                'status' => $toStatus,
                'reviewer_id' => $actor->id,
                'review_started_at' => $application->review_started_at ?? now(),
                'decision_at' => in_array($toStatus, [
                    Application::STATUS_ACCEPTED,
                    Application::STATUS_REJECTED,
                    Application::STATUS_WAITLISTED,
                ], true) ? now() : $application->decision_at,
            ])->save();

            $this->recordStatus($application, $fromStatus, $toStatus, $actor, $notes, $request);
            $this->auditLogger->record(
                $actor,
                'Admissions',
                'application_status_changed',
                'application',
                $application->id,
                beforeValues: ['status' => $fromStatus],
                afterValues: ['status' => $toStatus, 'reason' => $notes],
                request: $request,
            );

            return $application;
        });
    }

    public function admit(Application $application, User $actor, Request $request): array
    {
        return DB::transaction(function () use ($application, $actor, $request): array {
            $application = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();

            if ($application->status !== Application::STATUS_ACCEPTED) {
                throw ValidationException::withMessages([
                    'status' => ['Only accepted applications can be admitted.'],
                ]);
            }
            $course = $application->course;
            if ($course === null) {
                throw ValidationException::withMessages([
                    'course_id' => ['An application must have a course before the applicant can be admitted.'],
                ]);
            }

            $student = Student::query()->firstOrCreate(
                ['applicant_id' => $application->applicant_id],
                [
                    'student_number' => $this->studentNumbers->next(),
                    'campus_id' => $application->campus_id,
                    'status' => Student::STATUS_ACTIVE,
                ],
            );

            Enrollment::query()->firstOrCreate([
                'student_id' => $student->id,
                'course_id' => $application->course_id,
                'intake_id' => $application->intake_id,
            ], [
                'status' => 'active',
            ]);

            foreach ($application->documents()->orderBy('id')->get() as $applicationDocument) {
                $studentDocument = $student->documents()->firstOrCreate(
                    ['application_document_id' => $applicationDocument->id],
                    [
                        'document_type' => $applicationDocument->document_type,
                        'original_name' => $applicationDocument->original_name,
                        'mime_type' => $applicationDocument->mime_type,
                        'size_bytes' => $applicationDocument->size_bytes,
                        'storage_path' => $applicationDocument->storage_path,
                        'sha256' => $applicationDocument->sha256,
                        'verification_status' => $applicationDocument->verification_status,
                        'uploaded_by' => $applicationDocument->uploaded_by,
                        'verified_by' => $applicationDocument->verified_by,
                        'verified_at' => $applicationDocument->verified_at,
                        'verification_note' => $applicationDocument->verification_note,
                    ],
                );

                if ($studentDocument->wasRecentlyCreated) {
                    $this->auditLogger->record(
                        $actor,
                        'Admissions',
                        'application_document_transferred_to_student',
                        'student_document',
                        $studentDocument->id,
                        afterValues: [
                            'application_id' => $application->id,
                            'application_document_id' => $applicationDocument->id,
                            'student_id' => $student->id,
                        ],
                        request: $request,
                    );
                }
            }

            $feeQuote = $this->feeQuotes->forCourse($course, $application->intake_id);
            $invoice = null;
            if ($feeQuote !== null && ($feeQuote['fee_version_id'] === null || ! Invoice::query()
                ->where('student_id', $student->id)
                ->where('fee_version_id', $feeQuote['fee_version_id'])
                ->whereNull('voided_at')
                ->exists())) {
                $invoice = Invoice::query()->create([
                    'invoice_number' => 'INV-'.now()->format('Y').'-'.Str::upper((string) Str::ulid()),
                    'student_id' => $student->id,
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
            }

            $letter = $this->findOrIssueLetter($application, $student);

            $this->changeStatus($application, Application::STATUS_ADMITTED, $actor, 'Admitted to student record', $request);
            $this->auditLogger->record(
                $actor,
                'Admissions',
                'admitted',
                'application',
                $application->id,
                afterValues: [
                    'student_id' => $student->id,
                    'student_number' => $student->student_number,
                    'letter_number' => $letter->letter_number,
                    'invoice_id' => $invoice?->id,
                ],
                request: $request,
            );

            return [$student, $letter, $invoice];
        });
    }

    public function issueLetter(Application $application): AdmissionLetter
    {
        return DB::transaction(function () use ($application): AdmissionLetter {
            $lockedApplication = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            if (! in_array($lockedApplication->status, [Application::STATUS_ACCEPTED, Application::STATUS_ADMITTED], true)) {
                throw ValidationException::withMessages([
                    'application' => ['An admission letter is available only for accepted or admitted applications.'],
                ]);
            }

            $student = Applicant::query()->whereKey($lockedApplication->applicant_id)->firstOrFail()->student;

            return $this->findOrIssueLetter($lockedApplication, $student);
        });
    }

    private function findOrIssueLetter(Application $application, ?Student $student): AdmissionLetter
    {
        $letter = AdmissionLetter::query()->firstOrCreate(
            ['application_id' => $application->id],
            [
                'student_id' => $student?->id,
                'letter_number' => $this->nextLetterNumber(),
                'issued_at' => now(),
            ],
        );

        if ($student !== null && $letter->student_id !== $student->id) {
            $letter->forceFill(['student_id' => $student->id])->save();
        }

        return $letter;
    }

    private function recordStatus(
        Application $application,
        ?string $fromStatus,
        string $toStatus,
        User $actor,
        ?string $notes,
        Request $request,
    ): void {
        ApplicationStatusHistory::query()->create([
            'application_id' => $application->id,
            'changed_by' => $actor->exists ? $actor->id : null,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'notes' => $notes,
        ]);
    }

    private function nextApplicationNumber(): string
    {
        $year = now()->format('Y');
        $sequence = (int) Application::query()->whereYear('created_at', $year)->count() + 1;

        return 'APP-'.$year.'-'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    private function nextLetterNumber(): string
    {
        $year = now()->format('Y');
        $sequence = (int) AdmissionLetter::query()->whereYear('created_at', $year)->count() + 1;

        return 'AL-'.$year.'-'.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
    }
}
