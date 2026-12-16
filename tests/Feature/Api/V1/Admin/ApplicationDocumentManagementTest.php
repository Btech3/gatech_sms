<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\Campus;
use App\Models\Course;
use App\Models\Intake;
use App\Models\Role;
use App\Models\StudentDocument;
use App\Models\User;
use App\Services\Documents\ClamAvScanner;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

class ApplicationDocumentManagementTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[Group('TC-ADM-003-P')]
    #[Group('TC-ADM-003-N')]
    #[Group('TC-CRS-003-P')]
    public function test_verified_qualification_document_is_required_and_copied_on_admission(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('local');

        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $course = Course::factory()->create();
        $course->prerequisites()->create([
            'qualification' => 'Diploma in Computing',
            'severity' => 'hard',
        ]);
        $intake = Intake::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $course->id,
            'capacity' => 2,
            'applications_open_at' => now()->subDay(),
            'applications_close_at' => now()->addMonth(),
        ]);
        $application = Application::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'previous_qualification' => 'Diploma in Computing',
            'status' => Application::STATUS_UNDER_REVIEW,
        ]);
        $contents = '%PDF-1.4 qualification evidence';

        $this->mock(ClamAvScanner::class)
            ->shouldReceive('assertClean')
            ->once();

        $upload = $this->actingAs($registrar, 'web')
            ->post("/api/v1/admin/applications/{$application->id}/documents", [
                'document_type' => 'certificate',
                'file' => UploadedFile::fake()->createWithContent('certificate.pdf', $contents),
            ], ['Accept' => 'application/json'])
            ->assertCreated();
        $document = ApplicationDocument::query()->findOrFail($upload->json('data.id'));
        $encryptedContents = Storage::disk('local')->get($document->storage_path);

        $this->assertNotSame($contents, $encryptedContents);
        $this->assertSame($contents, Crypt::decryptString($encryptedContents));
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'Admissions',
            'action' => 'application_document_uploaded',
            'entity_id' => $document->id,
        ]);

        $this->actingAs($registrar, 'web')
            ->postJson("/api/v1/admin/applications/{$application->id}/decision", [
                'decision' => 'accept',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['prerequisite_override_reason']);

        $this->actingAs($registrar, 'web')
            ->postJson("/api/v1/admin/applications/{$application->id}/documents/{$document->id}/verify", [
                'verification_status' => 'rejected',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['note']);

        $this->actingAs($registrar, 'web')
            ->postJson("/api/v1/admin/applications/{$application->id}/documents/{$document->id}/verify", [
                'verification_status' => 'verified',
            ])
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'verified');

        $documentResponse = $this->actingAs($registrar, 'web')
            ->get("/api/v1/admin/applications/{$application->id}/documents/{$document->id}")
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $documentResponse->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $documentResponse->headers->get('Cache-Control'));
        $this->assertSame($contents, $documentResponse->getContent());

        $this->actingAs($registrar, 'web')
            ->postJson("/api/v1/admin/applications/{$application->id}/decision", [
                'decision' => 'accept',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', Application::STATUS_ACCEPTED);

        $this->actingAs($registrar, 'web')
            ->deleteJson("/api/v1/admin/applications/{$application->id}/documents/{$document->id}", [
                'reason' => 'Attempt to remove required evidence.',
            ])
            ->assertConflict();

        $admission = $this->actingAs($registrar, 'web')
            ->postJson("/api/v1/admin/applications/{$application->id}/admit")
            ->assertOk();
        $studentDocument = StudentDocument::query()
            ->where('application_document_id', $document->id)
            ->firstOrFail();

        $this->assertSame($admission->json('data.student_id'), $studentDocument->student_id);
        $this->assertSame($document->storage_path, $studentDocument->storage_path);
        $this->assertSame('verified', $studentDocument->verification_status);
        $this->assertSame($studentDocument->id, $document->fresh()->studentDocument->id);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'Admissions',
            'action' => 'application_document_transferred_to_student',
            'entity_id' => $studentDocument->id,
        ]);
    }

    #[Group('TC-ADM-003-N')]
    public function test_application_documents_are_campus_scoped_and_bound_to_their_application(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $otherCampus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $course = Course::factory()->create();
        $intake = Intake::factory()->create(['campus_id' => $campus->id, 'course_id' => $course->id]);
        $application = Application::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $course->id,
            'intake_id' => $intake->id,
        ]);
        $otherIntake = Intake::factory()->create([
            'campus_id' => $otherCampus->id,
            'course_id' => $course->id,
        ]);
        $otherApplication = Application::factory()->create([
            'campus_id' => $otherCampus->id,
            'course_id' => $course->id,
            'intake_id' => $otherIntake->id,
        ]);
        $document = $otherApplication->documents()->create([
            'document_type' => 'certificate',
            'original_name' => 'certificate.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 10,
            'storage_path' => 'applications/private/certificate.enc',
            'sha256' => hash('sha256', 'certificate'),
            'verification_status' => 'pending',
        ]);

        $this->actingAs($registrar, 'web')
            ->getJson("/api/v1/admin/applications/{$otherApplication->id}/documents")
            ->assertNotFound();

        $this->actingAs($registrar, 'web')
            ->getJson("/api/v1/admin/applications/{$application->id}/documents/{$document->id}")
            ->assertNotFound();
    }

    #[Group('TC-ADM-003-N')]
    public function test_application_document_upload_requires_authentication_and_permission(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $course = Course::factory()->create();
        $intake = Intake::factory()->create(['campus_id' => $campus->id, 'course_id' => $course->id]);
        $application = Application::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $course->id,
            'intake_id' => $intake->id,
        ]);
        $instructor = User::factory()->create([
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $instructor->roles()->attach(Role::query()->where('name', 'Instructor')->firstOrFail());
        $instructor->campuses()->attach($campus->id, ['is_primary' => true]);
        $payload = [
            'document_type' => 'certificate',
            'file' => UploadedFile::fake()->createWithContent('certificate.pdf', '%PDF-1.4 document data'),
        ];

        $this->post('/api/v1/admin/applications/'.$application->id.'/documents', $payload, ['Accept' => 'application/json'])
            ->assertUnauthorized();

        $this->actingAs($instructor, 'web')
            ->post('/api/v1/admin/applications/'.$application->id.'/documents', $payload, ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    #[Group('TC-ADM-003-N')]
    public function test_application_document_upload_fails_closed_when_scanning_is_unavailable(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('local');
        $campus = Campus::factory()->create();
        $course = Course::factory()->create();
        $intake = Intake::factory()->create(['campus_id' => $campus->id, 'course_id' => $course->id]);
        $application = Application::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $course->id,
            'intake_id' => $intake->id,
        ]);
        $payload = [
            'document_type' => 'certificate',
            'file' => UploadedFile::fake()->createWithContent('certificate.pdf', '%PDF-1.4 document data'),
        ];

        $registrar = $this->registrarAt($campus);
        config(['services.clamav.binary' => null]);
        $response = $this->actingAs($registrar, 'web')
            ->post('/api/v1/admin/applications/'.$application->id.'/documents', $payload, ['Accept' => 'application/json'])
            ->assertServiceUnavailable();

        $this->assertDatabaseCount('application_documents', 0);
        Storage::disk('local')->assertDirectoryEmpty('applications/'.$application->id.'/documents');
    }

    private function registrarAt(Campus $campus): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $role = Role::query()->where('name', 'Registrar / Admissions Officer')->firstOrFail();
        $user->roles()->attach($role);
        $user->campuses()->attach($campus->id, ['is_primary' => true]);

        return $user;
    }
}
