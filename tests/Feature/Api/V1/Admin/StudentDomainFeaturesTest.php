<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Models\AcademicClass;
use App\Models\Applicant;
use App\Models\AttendanceRecord;
use App\Models\Campus;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\Intake;
use App\Models\Invoice;
use App\Models\Permission;
use App\Models\Role;
use App\Models\ScheduledSession;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Documents\ClamAvScanner;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

class StudentDomainFeaturesTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[Group('TC-STU-004-P')]
    public function test_student_import_templates_support_csv_and_xlsx(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);

        $csv = $this->actingAs($registrar, 'web')
            ->get('/api/v1/admin/students/imports/template')
            ->assertOk();
        $this->assertStringContainsString('first_name,last_name', $csv->streamedContent());

        $this->actingAs($registrar, 'web')
            ->get('/api/v1/admin/students/imports/template?format=xlsx')
            ->assertOk()
            ->assertHeader(
                'content-type',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            );
    }

    #[Group('TC-STU-011-P')]
    public function test_cohort_membership_can_be_managed_and_used_to_filter_students(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $course = Course::factory()->create([
            'category_id' => CourseCategory::factory()->create()->id,
        ]);
        $intake = Intake::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $course->id,
        ]);
        $student = $this->student($campus);

        $group = $this->actingAs($registrar, 'web')
            ->postJson('/api/v1/admin/student-groups', [
                'campus_id' => $campus->id,
                'name' => '2026 Cohort',
                'type' => 'cohort',
                'course_id' => $course->id,
                'intake_id' => $intake->id,
            ])
            ->assertCreated()
            ->json('data');

        $this->actingAs($registrar, 'web')
            ->postJson("/api/v1/admin/student-groups/{$group['id']}/members", [
                'student_ids' => [$student->id],
            ])
            ->assertOk()
            ->assertJsonPath('data.member_count', 1);

        $this->actingAs($registrar, 'web')
            ->getJson("/api/v1/admin/students?cohort_id={$group['id']}")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $student->id);
    }

    #[Group('TC-STU-009-P')]
    public function test_student_document_upload_is_scanned_encrypted_and_audited(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('local');
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $this->grantPermission($registrar, 'Documents.Manage');
        $student = $this->student($campus);
        $contents = '%PDF-1.4 document data';
        $this->mock(ClamAvScanner::class)
            ->shouldReceive('assertClean')
            ->once();

        $response = $this->actingAs($registrar, 'web')
            ->post("/api/v1/admin/students/{$student->id}/documents", [
                'document_type' => 'id',
                'file' => UploadedFile::fake()->createWithContent('identity.pdf', $contents),
            ], ['Accept' => 'application/json'])
            ->assertCreated();
        $document = StudentDocument::query()->findOrFail($response->json('data.id'));
        $encryptedContents = Storage::disk('local')->get($document->storage_path);

        $this->assertNotSame($contents, $encryptedContents);
        $this->assertSame($contents, Crypt::decryptString($encryptedContents));
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'Documents',
            'action' => 'document_uploaded',
            'entity_id' => $document->id,
        ]);
    }

    #[Group('TC-STU-009-N')]
    public function test_student_document_upload_fails_closed_when_malware_scanning_is_not_configured(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('local');
        config(['services.clamav.binary' => null]);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $this->grantPermission($registrar, 'Documents.Manage');
        $student = $this->student($campus);

        $this->actingAs($registrar, 'web')
            ->post('/api/v1/admin/students/'.$student->id.'/documents', [
                'document_type' => 'id',
                'file' => UploadedFile::fake()->createWithContent('identity.pdf', '%PDF-1.4 document data'),
            ], ['Accept' => 'application/json'])
            ->assertServiceUnavailable();

        $this->assertDatabaseCount('student_documents', 0);
        Storage::disk('local')->assertDirectoryEmpty('students/'.$student->id.'/documents');
    }

    #[Group('TC-STU-004-P')]
    public function test_student_import_preview_confirms_valid_rows_and_records_the_result_report(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $csv = implode("\n", [
            'first_name,last_name,date_of_birth,gender,phone,email,guardian_name,guardian_phone,record_type',
            'Ada,Lovelace,2000-12-10,female,+1 555 123 9876,ada.import@example.test,,,',
        ]);

        $preview = $this->actingAs($registrar, 'web')
            ->post('/api/v1/admin/students/imports/preview', [
                'campus_id' => $campus->id,
                'file' => UploadedFile::fake()->createWithContent('students.csv', $csv),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.counts.valid', 1);
        $importId = $preview->json('data.id');

        $this->actingAs($registrar, 'web')
            ->postJson("/api/v1/admin/students/imports/{$importId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.counts.created', 1)
            ->assertJsonPath('data.counts.failed', 0);

        $this->assertDatabaseHas('students', [
            'campus_id' => $campus->id,
            'status' => Student::STATUS_ACTIVE,
        ]);
        $this->assertDatabaseHas('student_imports', [
            'id' => $importId,
            'status' => 'confirmed',
            'valid_count' => 1,
        ]);
        $this->actingAs($registrar, 'web')
            ->get("/api/v1/admin/students/imports/{$importId}/report")
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }

    #[Group('TC-STU-004-N')]
    public function test_student_import_duplicate_rows_are_skipped_when_the_preview_is_confirmed(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $existing = Applicant::factory()->create([
            'email' => 'existing.import@example.test',
            'campus_id' => $campus->id,
        ]);
        Student::query()->create([
            'student_number' => 'STU-EXIST-1001',
            'applicant_id' => $existing->id,
            'campus_id' => $campus->id,
            'status' => Student::STATUS_ACTIVE,
        ]);
        $csv = implode("\n", [
            'first_name,last_name,date_of_birth,gender,phone,email,guardian_name,guardian_phone,record_type',
            'Ada,Lovelace,2000-12-10,female,+1 555 123 9876,existing.import@example.test,,,',
        ]);

        $preview = $this->actingAs($registrar, 'web')
            ->post('/api/v1/admin/students/imports/preview', [
                'campus_id' => $campus->id,
                'file' => UploadedFile::fake()->createWithContent('duplicates.csv', $csv),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.counts.duplicates', 1);
        $importId = $preview->json('data.id');

        $this->actingAs($registrar, 'web')
            ->postJson("/api/v1/admin/students/imports/{$importId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.counts.created', 0)
            ->assertJsonPath('data.counts.skipped', 1);

        $this->assertDatabaseCount('students', 1);
    }

    #[Group('TC-STU-004-N')]
    public function test_a_row_conflict_does_not_rollback_other_valid_import_rows(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $csv = implode("\n", [
            'first_name,last_name,date_of_birth,gender,phone,email,guardian_name,guardian_phone,record_type',
            'First,Student,2000-12-10,female,+1 555 123 0001,first.import@example.test,,,',
            'Second,Student,2000-12-11,female,+1 555 123 0002,second.import@example.test,,,',
        ]);
        $preview = $this->actingAs($registrar, 'web')
            ->post('/api/v1/admin/students/imports/preview', [
                'campus_id' => $campus->id,
                'file' => UploadedFile::fake()->createWithContent('conflicting-rows.csv', $csv),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.counts.valid', 2);
        $importId = $preview->json('data.id');
        Applicant::factory()->create([
            'email' => 'first.import@example.test',
            'campus_id' => $campus->id,
        ]);

        $this->actingAs($registrar, 'web')
            ->postJson("/api/v1/admin/students/imports/{$importId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.counts.created', 1)
            ->assertJsonPath('data.counts.failed', 1);

        $this->assertDatabaseHas('applicants', ['email' => 'second.import@example.test']);
        $this->assertDatabaseCount('students', 1);
    }

    #[Group('TC-STU-004-N')]
    public function test_student_import_rejects_more_than_two_thousand_data_rows(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $rows = ['first_name,last_name,date_of_birth,gender,phone,email,guardian_name,guardian_phone,record_type'];
        for ($row = 0; $row < 2001; $row++) {
            $rows[] = 'Ada,Lovelace,2000-12-10,female,+1 555 123 4567,ada'.$row.'@example.test,,,';
        }

        $this->actingAs($registrar, 'web')
            ->post('/api/v1/admin/students/imports/preview', [
                'campus_id' => $campus->id,
                'file' => UploadedFile::fake()->createWithContent('too-many-rows.csv', implode("\n", $rows)),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);

        $this->assertDatabaseCount('student_imports', 0);
    }

    #[Group('TC-STU-004-N')]
    public function test_student_import_rejects_files_larger_than_five_megabytes(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);

        $this->actingAs($registrar, 'web')
            ->post('/api/v1/admin/students/imports/preview', [
                'campus_id' => $campus->id,
                'file' => UploadedFile::fake()->create('too-large.csv', 5121, 'text/csv'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);

        $this->assertDatabaseCount('student_imports', 0);
    }

    #[Group('TC-STU-004-P')]
    public function test_student_import_accepts_xlsx_rows(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $path = tempnam(sys_get_temp_dir(), 'student-import-test-');
        $writer = new XlsxWriter;

        try {
            $writer->openToFile($path);
            $writer->addRow(Row::fromValues([
                'first_name',
                'last_name',
                'date_of_birth',
                'gender',
                'phone',
                'email',
                'guardian_name',
                'guardian_phone',
                'record_type',
            ]));
            $writer->addRow(Row::fromValues([
                'Ada',
                'Lovelace',
                '2000-12-10',
                'female',
                '+1 555 123 9876',
                'ada.xlsx@example.test',
                '',
                '',
                '',
            ]));
            $writer->close();
            $contents = file_get_contents($path);
            $this->assertIsString($contents);
        } finally {
            if (is_file($path) && ! unlink($path)) {
                report(new \RuntimeException('Unable to remove the XLSX import test fixture.'));
            }
        }

        $this->actingAs($registrar, 'web')
            ->post('/api/v1/admin/students/imports/preview', [
                'campus_id' => $campus->id,
                'file' => UploadedFile::fake()->createWithContent('students.xlsx', $contents),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.counts.valid', 1);
    }

    #[Group('TC-STU-008-P')]
    public function test_student_attendance_summary_uses_present_late_absent_and_excused_records(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $student = $this->student($campus);
        $course = Course::factory()->create([
            'category_id' => CourseCategory::factory()->create()->id,
        ]);
        $intake = Intake::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $course->id,
        ]);
        $class = AcademicClass::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $course->id,
            'intake_id' => $intake->id,
        ]);
        foreach (['present', 'late', 'absent', 'excused'] as $index => $status) {
            $startsAt = now()->subDays($index + 1);
            $session = ScheduledSession::query()->create([
                'class_id' => $class->id,
                'room_id' => $class->room_id,
                'title' => 'Attendance summary session',
                'starts_at' => $startsAt,
                'ends_at' => $startsAt->copy()->addHour(),
                'status' => 'completed',
            ]);
            AttendanceRecord::query()->create([
                'scheduled_session_id' => $session->id,
                'student_id' => $student->id,
                'status' => $status,
                'marked_by' => $registrar->id,
                'marked_at' => now(),
            ]);
        }

        $this->actingAs($registrar, 'web')
            ->getJson("/api/v1/admin/students/{$student->id}/attendance")
            ->assertOk()
            ->assertJsonPath('data.by_class.0.present', 1)
            ->assertJsonPath('data.by_class.0.late', 1)
            ->assertJsonPath('data.by_class.0.absent', 1)
            ->assertJsonPath('data.by_class.0.excused', 1)
            ->assertJsonPath('data.by_class.0.attendance_percentage', 66.67);
    }

    #[Group('TC-STU-008-P')]
    public function test_finance_officer_sees_real_student_invoice_balance(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $financeOfficer = User::factory()->create([
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $role = Role::query()->where('name', 'Finance Officer')->firstOrFail();
        $financeOfficer->roles()->attach($role);
        $financeOfficer->campuses()->attach($campus, ['is_primary' => true]);
        $student = $this->student($campus);
        Invoice::query()->create([
            'invoice_number' => 'INV-STUDENT-PROFILE-001',
            'student_id' => $student->id,
            'currency' => 'USD',
            'total_amount' => 150,
            'paid_amount' => 50,
            'status' => 'partial',
            'issued_at' => now(),
        ]);

        $this->actingAs($financeOfficer, 'web')
            ->getJson("/api/v1/admin/students/{$student->id}/payments")
            ->assertOk()
            ->assertJsonPath('data.balances.0.currency', 'USD')
            ->assertJsonPath('data.balances.0.outstanding_amount', '100.00');
    }

    #[Group('TC-STU-008-N')]
    public function test_student_payment_profile_requires_payments_view_permission(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $student = $this->student($campus);

        $this->actingAs($registrar, 'web')
            ->getJson("/api/v1/admin/students/{$student->id}/payments")
            ->assertForbidden();
    }

    #[Group('TC-STU-012-P')]
    public function test_student_activity_timeline_filters_and_paginates_audit_events(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $this->grantPermission($registrar, 'Audit.View');
        $student = $this->student($campus);
        app(AuditLogger::class)->record(
            $registrar,
            'Students',
            'status_changed',
            'student',
            $student->id,
            afterValues: ['status' => 'inactive'],
        );

        $this->actingAs($registrar, 'web')
            ->getJson("/api/v1/admin/students/{$student->id}/activity?action=status_changed&per_page=25")
            ->assertOk()
            ->assertJsonPath('data.data.0.entity_id', $student->id)
            ->assertJsonPath('data.data.0.action', 'status_changed');
    }

    #[Group('TC-STU-012-N')]
    public function test_student_activity_timeline_requires_audit_view_permission(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $student = $this->student($campus);

        $this->actingAs($registrar, 'web')
            ->getJson("/api/v1/admin/students/{$student->id}/activity")
            ->assertForbidden();
    }

    private function student(Campus $campus): Student
    {
        $applicant = Applicant::factory()->create([
            'email' => fake()->unique()->safeEmail(),
            'campus_id' => $campus->id,
        ]);

        return Student::query()->create([
            'student_number' => 'STU-DOMAIN-'.fake()->unique()->numerify('####'),
            'applicant_id' => $applicant->id,
            'campus_id' => $campus->id,
            'status' => Student::STATUS_ACTIVE,
        ]);
    }

    private function registrarAt(Campus $campus): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $role = Role::query()->where('name', 'Registrar / Admissions Officer')->firstOrFail();
        $user->roles()->attach($role);
        $user->campuses()->attach($campus, ['is_primary' => true]);

        return $user;
    }

    private function grantPermission(User $user, string $permissionName): void
    {
        $role = $user->roles()->firstOrFail();
        $permission = Permission::query()->where('name', $permissionName)->firstOrFail();
        $role->permissions()->syncWithoutDetaching([$permission->id]);
    }
}
