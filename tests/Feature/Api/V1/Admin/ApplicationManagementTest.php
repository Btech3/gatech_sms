<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Models\AdmissionLetter;
use App\Models\Application;
use App\Models\Campus;
use App\Models\Course;
use App\Models\Intake;
use App\Models\Role;
use App\Models\User;
use App\Notifications\PublicApplicationVerificationNotification;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

class ApplicationManagementTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[Group('TC-ADM-001-P')]
    #[Group('TC-ADM-001-N')]
    public function test_application_pipeline_filters_by_status_and_search(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $underReview = Application::factory()->create([
            'application_number' => 'APP-PIPELINE-001',
            'status' => Application::STATUS_UNDER_REVIEW,
        ]);
        $this->travelTo(now()->subDays(3));
        $underReview->statusHistory()->create([
            'changed_by' => $administrator->id,
            'from_status' => Application::STATUS_SUBMITTED,
            'to_status' => Application::STATUS_UNDER_REVIEW,
            'notes' => 'Review started',
        ]);
        $this->travelBack();
        Application::factory()->create([
            'application_number' => 'APP-PIPELINE-002',
            'status' => Application::STATUS_SUBMITTED,
        ]);

        $this->actingAs($administrator, 'web')
            ->getJson('/api/v1/admin/applications?status=under_review&search=PIPELINE-001')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $underReview->id)
            ->assertJsonPath('data.0.days_in_status', 3);

        $this->actingAs($administrator, 'web')
            ->getJson('/api/v1/admin/applications?status=waitlisted')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    #[Group('TC-ADM-001-N')]
    public function test_days_in_status_is_not_negative_for_a_future_status_event(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $application = Application::factory()->create([
            'application_number' => 'APP-FUTURE-STATUS',
            'status' => Application::STATUS_UNDER_REVIEW,
        ]);
        $application->statusHistory()->create([
            'changed_by' => $administrator->id,
            'from_status' => Application::STATUS_SUBMITTED,
            'to_status' => Application::STATUS_UNDER_REVIEW,
            'notes' => 'Future-dated event',
            'created_at' => now()->addDay(),
        ]);

        $this->actingAs($administrator, 'web')
            ->getJson('/api/v1/admin/applications?search=APP-FUTURE-STATUS')
            ->assertOk()
            ->assertJsonPath('data.0.days_in_status', 0);
    }

    #[Group('TC-ADM-002-P')]
    #[Group('TC-ADM-003-P')]
    #[Group('TC-ADM-009-P')]
    #[Group('TC-ADM-006-P')]
    #[Group('TC-ADM-007-P')]
    public function test_registrar_can_create_submit_review_and_admit_an_application(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $campus = Campus::factory()->create();
        $course = Course::factory()->create();
        $intake = Intake::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $course->id,
            'capacity' => 5,
            'applications_open_at' => now()->subDay(),
            'applications_close_at' => now()->addMonth(),
        ]);
        $course->forceFill(['fee_amount' => 450])->save();

        $response = $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/applications', [
                'intake_id' => $intake->id,
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'email' => 'ada.applicant@example.test',
                'submit' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', Application::STATUS_SUBMITTED)
            ->assertJsonPath('duplicate_applicant_warning', false);

        $application = Application::query()->findOrFail($response->json('data.id'));
        $this->assertStringStartsWith('APP-', $application->application_number);
        $this->assertDatabaseHas('application_status_history', [
            'application_id' => $application->id,
            'to_status' => Application::STATUS_SUBMITTED,
        ]);

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/applications/{$application->id}/review", [
                'notes' => 'Eligibility checked',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', Application::STATUS_UNDER_REVIEW);

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/applications/{$application->id}/decision", [
                'decision' => 'accept',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', Application::STATUS_ACCEPTED);

        $admissionResponse = $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/applications/{$application->id}/admit")
            ->assertOk()
            ->assertJsonPath('data.status', Application::STATUS_ADMITTED)
            ->assertJsonStructure(['data' => ['student_id', 'student_number', 'letter_number', 'invoice']])
            ->assertJsonPath('data.invoice.total_amount', '450.00');

        $this->assertDatabaseHas('students', [
            'campus_id' => $campus->id,
        ]);
        $this->assertDatabaseHas('enrollments', [
            'intake_id' => $intake->id,
            'course_id' => $course->id,
        ]);
        $this->assertDatabaseHas('admission_letters', [
            'application_id' => $application->id,
        ]);
        $this->assertDatabaseHas('invoices', [
            'student_id' => $admissionResponse->json('data.student_id'),
            'total_amount' => 450,
        ]);
        $this->assertDatabaseHas('invoice_lines', [
            'description' => 'Tuition',
            'amount' => 450,
        ]);
        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/applications/{$application->id}/admit")
            ->assertUnprocessable();
        $this->assertDatabaseCount('students', 1);
        $this->assertDatabaseCount('invoices', 1);

        $letterResponse = $this->actingAs($administrator, 'web')
            ->getJson("/api/v1/admin/applications/{$application->id}/letter")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $letterResponse->getContent());
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'admission_letter',
            'entity_id' => AdmissionLetter::query()->where('application_id', $application->id)->value('id'),
            'action' => 'admission_letter_reprinted',
        ]);
    }

    #[Group('TC-ADM-002-P')]
    public function test_application_stores_previous_qualification_for_admissions_review(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $course = Course::factory()->create();
        $intake = Intake::factory()->create([
            'course_id' => $course->id,
            'applications_open_at' => now()->subDay(),
            'applications_close_at' => now()->addMonth(),
        ]);

        $response = $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/applications', [
                'intake_id' => $intake->id,
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'email' => 'ada.qualification@example.test',
                'date_of_birth' => today()->subYears(17)->toDateString(),
                'guardian_name' => 'Ann Lovelace',
                'guardian_phone' => '+1 555 123 0000',
                'previous_qualification' => 'Diploma in Computing',
                'submit' => true,
            ])
            ->assertCreated();

        $applicationId = $response->json('data.id');
        $this->assertDatabaseHas('applications', [
            'id' => $applicationId,
            'previous_qualification' => 'Diploma in Computing',
        ]);
        $this->assertDatabaseHas('applicants', [
            'email' => 'ada.qualification@example.test',
            'guardian_name' => 'Ann Lovelace',
            'guardian_phone' => '+1 555 123 0000',
        ]);

        $this->actingAs($administrator, 'web')
            ->getJson("/api/v1/admin/applications/{$applicationId}")
            ->assertOk()
            ->assertJsonPath('data.previous_qualification', 'Diploma in Computing');
    }

    #[Group('TC-ADM-002-N')]
    public function test_application_requires_guardian_details_for_an_applicant_under_eighteen(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $course = Course::factory()->create();
        $intake = Intake::factory()->create([
            'course_id' => $course->id,
            'applications_open_at' => now()->subDay(),
            'applications_close_at' => now()->addMonth(),
        ]);

        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/applications', [
                'intake_id' => $intake->id,
                'first_name' => 'Young',
                'last_name' => 'Applicant',
                'email' => 'young.applicant@example.test',
                'date_of_birth' => today()->subYears(16)->toDateString(),
                'submit' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['guardian_name', 'guardian_phone']);

        $this->assertDatabaseCount('applications', 0);
    }

    #[Group('TC-ADM-002-N')]
    public function test_application_rejects_malformed_applicant_and_guardian_phone_numbers(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $course = Course::factory()->create();
        $intake = Intake::factory()->create([
            'course_id' => $course->id,
            'applications_open_at' => now()->subDay(),
            'applications_close_at' => now()->addMonth(),
        ]);

        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/applications', [
                'intake_id' => $intake->id,
                'first_name' => 'Young',
                'last_name' => 'Applicant',
                'email' => 'invalid.phone@example.test',
                'date_of_birth' => today()->subYears(16)->toDateString(),
                'phone' => 'letters-only',
                'guardian_name' => 'Guardian',
                'guardian_phone' => 'letters-only',
                'submit' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone', 'guardian_phone']);

        $this->assertDatabaseCount('applications', 0);
    }

    #[Group('TC-ADM-004-N')]
    public function test_rejection_requires_a_reason_and_full_intake_cannot_be_accepted(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $course = Course::factory()->create();
        $intake = Intake::factory()->create([
            'course_id' => $course->id,
            'capacity' => 1,
            'applications_open_at' => now()->subDay(),
            'applications_close_at' => now()->addMonth(),
        ]);
        $application = Application::factory()->create([
            'intake_id' => $intake->id,
            'campus_id' => $intake->campus_id,
            'status' => Application::STATUS_UNDER_REVIEW,
        ]);

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/applications/{$application->id}/decision", [
                'decision' => 'reject',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);

        Application::factory()->create([
            'intake_id' => $intake->id,
            'campus_id' => $intake->campus_id,
            'status' => Application::STATUS_ACCEPTED,
        ]);

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/applications/{$application->id}/decision", [
                'decision' => 'accept',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['decision']);

        $this->assertNotSame(Application::STATUS_ACCEPTED, $application->fresh()->status);
    }

    #[Group('TC-ADM-010-N')]
    public function test_public_admissions_is_disabled_by_default(): void
    {
        config(['app.admissions_public_enabled' => false]);
        $intake = Intake::factory()->create([
            'applications_open_at' => now()->subDay(),
            'applications_close_at' => now()->addMonth(),
        ]);

        $this->postJson('/api/v1/auth/admissions/applications', [
            'intake_id' => $intake->id,
            'first_name' => 'Public',
            'last_name' => 'Applicant',
            'email' => 'public@example.test',
        ])
            ->assertNotFound();
    }

    #[Group('TC-ADM-010-P')]
    public function test_public_admissions_configuration_exposes_only_client_safe_values(): void
    {
        config([
            'app.admissions_public_enabled' => true,
            'app.privacy_notice_url' => 'https://school.example.test/privacy',
            'app.privacy_notice_version' => '2026-01',
            'services.turnstile.site_key' => 'public-site-key',
            'services.turnstile.secret_key' => 'private-server-secret',
            'services.turnstile.expected_hostname' => 'school.example.test',
        ]);

        $this->getJson('/api/v1/auth/admissions/config')
            ->assertOk()
            ->assertJsonPath('data.privacy_notice_url', 'https://school.example.test/privacy')
            ->assertJsonPath('data.privacy_notice_version', '2026-01')
            ->assertJsonPath('data.turnstile_site_key', 'public-site-key')
            ->assertJsonPath('data.turnstile_action', 'public-admissions')
            ->assertJsonMissing(['private-server-secret'])
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    #[Group('TC-ADM-010-N')]
    public function test_public_submission_requires_consent_and_rejects_failed_captcha(): void
    {
        config([
            'app.admissions_public_enabled' => true,
            'app.privacy_notice_url' => 'https://school.example.test/privacy',
            'app.privacy_notice_version' => '2026-01',
            'services.turnstile.site_key' => 'test-site-key',
            'services.turnstile.secret_key' => 'test-secret-key',
            'services.turnstile.expected_hostname' => 'school.example.test',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'challenges.cloudflare.com/turnstile/v0/siteverify' => Http::sequence()
                ->push(['success' => false, 'hostname' => 'school.example.test'])
                ->push([
                    'success' => true,
                    'hostname' => 'school.example.test',
                    'action' => 'unexpected-action',
                ]),
        ]);
        $intake = Intake::factory()->create([
            'applications_open_at' => now()->subDay(),
            'applications_close_at' => now()->addMonth(),
        ]);
        $payload = [
            'intake_id' => $intake->id,
            'first_name' => 'Public',
            'last_name' => 'Applicant',
            'email' => 'public-validation@example.test',
            'captcha_token' => 'invalid-turnstile-token',
        ];

        $this->postJson('/api/v1/auth/admissions/applications', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['privacy_consent']);

        $this->postJson('/api/v1/auth/admissions/applications', [
            ...$payload,
            'privacy_consent' => true,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['captcha_token']);

        $this->postJson('/api/v1/auth/admissions/applications', [
            ...$payload,
            'email' => 'wrong-captcha-action@example.test',
            'privacy_consent' => true,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['captcha_token']);

        $this->assertDatabaseCount('applications', 0);
    }

    #[Group('TC-ADM-010-N')]
    public function test_public_submission_cannot_override_the_course_configured_for_an_intake(): void
    {
        config([
            'app.admissions_public_enabled' => true,
            'app.privacy_notice_url' => 'https://school.example.test/privacy',
            'app.privacy_notice_version' => '2026-01',
            'services.turnstile.site_key' => 'test-site-key',
            'services.turnstile.secret_key' => 'test-secret-key',
            'services.turnstile.expected_hostname' => 'school.example.test',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response([
                'success' => true,
                'hostname' => 'school.example.test',
                'action' => 'public-admissions',
            ]),
        ]);
        $intakeCourse = Course::factory()->create();
        $differentCourse = Course::factory()->create();
        $intake = Intake::factory()->create([
            'course_id' => $intakeCourse->id,
            'applications_open_at' => now()->subDay(),
            'applications_close_at' => now()->addMonth(),
        ]);

        $this->postJson('/api/v1/auth/admissions/applications', [
            'intake_id' => $intake->id,
            'course_id' => $differentCourse->id,
            'first_name' => 'Public',
            'last_name' => 'Applicant',
            'email' => 'mismatched-course@example.test',
            'privacy_consent' => true,
            'captcha_token' => 'valid-turnstile-token',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['course_id']);

        $this->assertDatabaseCount('applications', 0);
    }

    #[Group('TC-ADM-010-N')]
    public function test_returns_404_for_empty_payload_when_public_admissions_are_disabled(): void
    {
        config(['app.admissions_public_enabled' => false]);

        $this->postJson('/api/v1/auth/admissions/applications')
            ->assertNotFound();

        $this->assertDatabaseCount('applications', 0);
    }

    #[Group('TC-ADM-005-P')]
    #[Group('TC-ADM-005-N')]
    #[Group('TC-ADM-008-P')]
    public function test_waitlist_and_withdrawal_work_in_controlled_state_transitions(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $course = Course::factory()->create();
        $intake = Intake::factory()->create([
            'course_id' => $course->id,
            'capacity' => 1,
            'applications_open_at' => now()->subDay(),
            'applications_close_at' => now()->addMonth(),
        ]);
        $waitlisted = Application::factory()->create([
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'campus_id' => $intake->campus_id,
            'status' => Application::STATUS_UNDER_REVIEW,
        ]);
        $nextWaitlisted = Application::factory()->create([
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'campus_id' => $intake->campus_id,
            'status' => Application::STATUS_UNDER_REVIEW,
        ]);

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/applications/{$waitlisted->id}/decision", [
                'decision' => 'waitlist',
                'waitlist_expires_at' => now()->addDays(14)->toDateTimeString(),
            ])
            ->assertOk()
            ->assertJsonPath('data.status', Application::STATUS_WAITLISTED)
            ->assertJsonPath('data.waitlist_position', 1);
        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/applications/{$nextWaitlisted->id}/decision", [
                'decision' => 'waitlist',
                'waitlist_expires_at' => now()->addDays(14)->toDateTimeString(),
            ])
            ->assertOk()
            ->assertJsonPath('data.waitlist_position', 2);
        $accepted = Application::factory()->create([
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'campus_id' => $intake->campus_id,
            'status' => Application::STATUS_ACCEPTED,
        ]);
        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/applications/{$waitlisted->id}/waitlist/promote")
            ->assertConflict();
        $accepted->update(['status' => Application::STATUS_WITHDRAWN]);

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/applications/{$waitlisted->id}/withdraw", [
                'reason' => 'Applicant changed plans',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', Application::STATUS_WITHDRAWN);

        $this->assertNotNull($waitlisted->fresh()->withdrawn_at);
        $this->assertSame(1, $nextWaitlisted->fresh()->waitlist_position);
        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/applications/{$nextWaitlisted->id}/waitlist/promote")
            ->assertOk()
            ->assertJsonPath('data.status', Application::STATUS_ACCEPTED);
        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/applications/{$nextWaitlisted->id}/withdraw", [
                'reason' => 'Applicant accepted another offer.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', Application::STATUS_WITHDRAWN);
    }

    #[Group('TC-ADM-010-P')]
    public function test_public_submission_requires_consent_and_captcha_then_verifies_email_before_status_lookup(): void
    {
        config(['app.admissions_public_enabled' => true]);
        config([
            'app.privacy_notice_url' => 'https://school.example.test/privacy',
            'app.privacy_notice_version' => '2026-01',
            'services.turnstile.site_key' => 'test-site-key',
            'services.turnstile.secret_key' => 'test-secret-key',
            'services.turnstile.expected_hostname' => 'school.example.test',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response([
                'success' => true,
                'hostname' => 'school.example.test',
                'action' => 'public-admissions',
            ]),
        ]);
        Notification::fake();
        $course = Course::factory()->create();
        $intake = Intake::factory()->create([
            'course_id' => $course->id,
            'applications_open_at' => now()->subDay(),
            'applications_close_at' => now()->addMonth(),
        ]);

        $this->postJson('/api/v1/auth/admissions/applications', [
            'intake_id' => $intake->id,
            'first_name' => 'Public',
            'last_name' => 'Applicant',
            'email' => 'enabled-public@example.test',
            'privacy_consent' => true,
            'captcha_token' => 'valid-turnstile-token',
        ])
            ->assertAccepted()
            ->assertJsonPath('verification_required', true)
            ->assertJsonMissingPath('data');

        $application = Application::query()->whereHas('applicant', fn ($query) => $query
            ->where('email', 'enabled-public@example.test'))->firstOrFail();
        $this->assertSame(Application::STATUS_SUBMITTED, $application->status);
        $this->assertNotNull($application->public_privacy_consent_at);
        $this->assertSame('2026-01', $application->public_privacy_notice_version);
        $this->assertNotNull($application->public_reference);
        $this->assertNotNull($application->public_email_verification_token_hash);
        $this->assertDatabaseHas('applications', [
            'status' => Application::STATUS_SUBMITTED,
            'public_reference' => $application->public_reference,
        ]);

        $verificationUrl = null;
        Notification::assertSentOnDemand(
            PublicApplicationVerificationNotification::class,
            function (
                PublicApplicationVerificationNotification $notification,
                array $channels,
                AnonymousNotifiable $notifiable,
            ) use (&$verificationUrl, $application): bool {
                $this->assertSame('enabled-public@example.test', $notifiable->routes['mail']);
                $this->assertSame($application->public_reference, $notification->applicationReference);
                $this->assertContains('mail', $channels);
                $verificationUrl = $notification->verificationUrl;

                return true;
            },
        );
        $this->assertIsString($verificationUrl);

        $this->postJson('/api/v1/auth/admissions/applications/status', [
            'application_reference' => $application->public_reference,
            'email' => 'enabled-public@example.test',
        ])->assertNotFound();

        $verificationPath = parse_url($verificationUrl, PHP_URL_PATH);
        parse_str((string) parse_url($verificationUrl, PHP_URL_QUERY), $verificationQuery);
        $verificationToken = $verificationQuery['token'];
        $this->get($verificationUrl)
            ->assertOk()
            ->assertSee('Confirm email address')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson($verificationPath, ['token' => 'invalid-token'])
            ->assertUnprocessable();
        $application->forceFill([
            'public_email_verification_expires_at' => now()->subSecond(),
        ])->save();
        $this->postJson($verificationPath, ['token' => $verificationToken])->assertUnprocessable();
        $application->forceFill([
            'public_email_verification_expires_at' => now()->addHour(),
        ])->save();
        $this->postJson($verificationPath, ['token' => $verificationToken])->assertOk();
        $this->assertNotNull($application->fresh()->public_email_verified_at);
        $this->assertNull($application->fresh()->public_email_verification_token_hash);
        $this->postJson($verificationPath, ['token' => $verificationToken])
            ->assertUnprocessable();

        $this->postJson('/api/v1/auth/admissions/applications/status', [
            'application_reference' => $application->public_reference,
            'email' => 'enabled-public@example.test',
        ])
            ->assertOk()
            ->assertJsonPath('data.application_reference', $application->public_reference)
            ->assertJsonPath('data.status', 'new')
            ->assertJsonMissingPath('data.decision_reason');

        $this->postJson('/api/v1/auth/admissions/applications/status', [
            'application_reference' => $application->public_reference,
            'email' => 'wrong@example.test',
        ])->assertNotFound();
    }

    #[Group('TC-CRS-003-P')]
    #[Group('TC-CRS-003-N')]
    public function test_accepting_with_unmet_prerequisites_requires_a_permitted_reasoned_override(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $prerequisite = Course::factory()->create();
        $course = Course::factory()->create();
        $course->prerequisites()->create([
            'prerequisite_course_id' => $prerequisite->id,
            'severity' => 'hard',
        ]);
        $intake = Intake::factory()->create([
            'course_id' => $course->id,
            'capacity' => 2,
        ]);
        $application = Application::factory()->create([
            'intake_id' => $intake->id,
            'course_id' => $course->id,
            'campus_id' => $intake->campus_id,
            'status' => Application::STATUS_UNDER_REVIEW,
        ]);

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/applications/{$application->id}/decision", [
                'decision' => 'accept',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['prerequisite_override_reason']);

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/applications/{$application->id}/decision", [
                'decision' => 'accept',
                'prerequisite_override_reason' => 'Verified equivalent prior learning.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', Application::STATUS_ACCEPTED);

        $this->assertSame('Verified equivalent prior learning.', $application->fresh()->decision_reason);
        $this->assertDatabaseHas('application_status_history', [
            'application_id' => $application->id,
            'notes' => 'Verified equivalent prior learning.',
        ]);
    }

    #[Group('TC-ADM-009-P')]
    public function test_review_can_reopen_a_rejected_application(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $application = Application::factory()->create([
            'status' => Application::STATUS_REJECTED,
        ]);

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/applications/{$application->id}/review", [
                'notes' => 'Additional information received.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', Application::STATUS_UNDER_REVIEW);
    }

    #[Group('TC-ADM-004-P')]
    public function test_rejection_with_a_reason_is_recorded(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $application = Application::factory()->create([
            'status' => Application::STATUS_UNDER_REVIEW,
        ]);

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/applications/{$application->id}/decision", [
                'decision' => 'reject',
                'reason' => 'Eligibility criteria were not met.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', Application::STATUS_REJECTED)
            ->assertJsonPath('data.decision_reason', 'Eligibility criteria were not met.');
    }

    #[Group('TC-ADM-009-N')]
    public function test_invalid_application_status_transition_returns_conflict(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $course = Course::factory()->create();
        $intake = Intake::factory()->create(['course_id' => $course->id]);
        $application = Application::factory()->create([
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'campus_id' => $intake->campus_id,
            'status' => Application::STATUS_DRAFT,
        ]);

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/applications/{$application->id}/decision", [
                'decision' => 'accept',
            ])
            ->assertConflict();

        $this->assertSame(Application::STATUS_DRAFT, $application->fresh()->status);
    }

    #[Group('TC-ADM-007-P')]
    #[Group('TC-ADM-007-N')]
    public function test_admission_letter_is_available_for_accepted_applications_only(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $course = Course::factory()->create();
        $intake = Intake::factory()->create(['course_id' => $course->id]);
        $accepted = Application::factory()->create([
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'campus_id' => $intake->campus_id,
            'status' => Application::STATUS_ACCEPTED,
        ]);

        $this->actingAs($administrator, 'web')
            ->getJson("/api/v1/admin/applications/{$accepted->id}/letter")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertDatabaseHas('admission_letters', [
            'application_id' => $accepted->id,
            'student_id' => null,
        ]);

        $rejected = Application::factory()->create([
            'status' => Application::STATUS_REJECTED,
        ]);
        $this->actingAs($administrator, 'web')
            ->getJson("/api/v1/admin/applications/{$rejected->id}/letter")
            ->assertConflict();
    }

    #[Group('TC-CRS-002-P')]
    public function test_admission_uses_the_latest_fee_version_effective_on_the_admission_date(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $course = Course::factory()->create(['fee_amount' => 0]);
        $intake = Intake::factory()->create(['course_id' => $course->id]);
        $application = Application::factory()->create([
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'campus_id' => $intake->campus_id,
            'status' => Application::STATUS_ACCEPTED,
        ]);
        $currentFeeVersionId = DB::table('course_fee_versions')->insertGetId([
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'version' => 1,
            'currency' => 'USD',
            'total_amount' => 100,
            'effective_on' => today()->subDay()->toDateString(),
            'changed_by' => $administrator->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('course_fee_components')->insert([
            'fee_version_id' => $currentFeeVersionId,
            'name' => 'Tuition',
            'amount' => 100,
            'is_mandatory' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $futureFeeVersionId = DB::table('course_fee_versions')->insertGetId([
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'version' => 2,
            'currency' => 'USD',
            'total_amount' => 250,
            'effective_on' => today()->addMonth()->toDateString(),
            'changed_by' => $administrator->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('course_fee_components')->insert([
            'fee_version_id' => $futureFeeVersionId,
            'name' => 'Tuition',
            'amount' => 250,
            'is_mandatory' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/applications/{$application->id}/admit")
            ->assertOk()
            ->assertJsonPath('data.invoice.total_amount', '100.00');
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $role = Role::query()->where('name', $roleName)->firstOrFail();
        $user->roles()->attach($role);

        return $user;
    }
}
