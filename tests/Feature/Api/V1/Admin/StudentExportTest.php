<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Jobs\GenerateStudentExport;
use App\Models\Applicant;
use App\Models\Campus;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentExport;
use App\Models\User;
use App\Notifications\StudentExportReadyNotification;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\CampusAccess;
use App\Services\Students\StudentExportGenerator;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

class StudentExportTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[Group('TC-STU-005-P')]
    public function test_downloads_a_small_filtered_csv_without_sensitive_columns_and_audits_the_export(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('local');
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $student = $this->student($campus);

        $response = $this->actingAs($registrar, 'web')
            ->postJson('/api/v1/admin/students/export', [
                'format' => 'csv',
                'filters' => ['search' => $student->student_number],
            ])
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $this->assertStringContainsString($student->student_number, $response->streamedContent());
        $this->assertStringNotContainsString('date_of_birth', $response->streamedContent());
        $this->assertDatabaseHas('student_exports', [
            'created_by' => $registrar->id,
            'status' => 'completed',
            'row_count' => 1,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'Students',
            'action' => 'exported',
            'entity_type' => 'student_export',
        ]);
    }

    #[Group('TC-STU-005-N')]
    public function test_sensitive_student_export_columns_require_the_manage_permission(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $role = Role::query()->where('name', 'Registrar / Admissions Officer')->firstOrFail();
        $role->permissions()->detach(
            Permission::query()->where('name', 'Students.Manage')->value('id'),
        );
        $registrar = $this->registrarAt($campus);

        $this->actingAs($registrar, 'web')
            ->postJson('/api/v1/admin/students/export', [
                'format' => 'csv',
                'columns' => ['student_number', 'date_of_birth'],
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('student_exports', 0);
    }

    #[Group('TC-STU-005-P')]
    public function test_queues_exports_above_five_thousand_rows(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $this->createStudents($campus, 5001);
        Queue::fake([GenerateStudentExport::class]);

        $response = $this->actingAs($registrar, 'web')
            ->postJson('/api/v1/admin/students/export', ['format' => 'csv'])
            ->assertAccepted()
            ->assertJsonPath('export.status', 'queued');

        $this->assertDatabaseHas('student_exports', [
            'id' => $response->json('export.id'),
            'status' => 'queued',
            'created_by' => $registrar->id,
        ]);
        Queue::assertPushed(
            GenerateStudentExport::class,
            fn (GenerateStudentExport $job): bool => $job->exportId === $response->json('export.id'),
        );
    }

    #[Group('TC-STU-005-N')]
    public function test_export_status_and_download_are_not_visible_to_another_user(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('local');
        $campus = Campus::factory()->create();
        $owner = $this->registrarAt($campus);
        $otherRegistrar = $this->registrarAt($campus);
        $export = $this->completedExport($owner);
        $exportId = $export->id;

        $this->actingAs($otherRegistrar, 'web')
            ->getJson("/api/v1/admin/student-exports/{$exportId}")
            ->assertNotFound();
        $this->actingAs($otherRegistrar, 'web')
            ->getJson("/api/v1/admin/student-exports/{$exportId}/download")
            ->assertNotFound();
    }

    #[Group('TC-STU-005-P')]
    public function test_export_owner_can_view_status_and_download_the_file(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('local');
        $campus = Campus::factory()->create();
        $owner = $this->registrarAt($campus);
        $export = $this->completedExport($owner);

        $this->actingAs($owner, 'web')
            ->getJson("/api/v1/admin/student-exports/{$export->id}")
            ->assertOk()
            ->assertJsonPath('export.status', 'completed');
        $download = $this->get("/api/v1/admin/student-exports/{$export->id}/download")
            ->assertOk();

        $this->assertSame('STU-EXPORT-0001', $download->streamedContent());
    }

    #[Group('TC-STU-005-N')]
    public function test_export_download_is_revoked_when_the_owner_loses_campus_access(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('local');
        $campus = Campus::factory()->create();
        $owner = $this->registrarAt($campus);
        $export = StudentExport::query()->create([
            'created_by' => $owner->id,
            'filters' => ['campus_scope_ids' => [$campus->id]],
            'columns' => ['student_number'],
            'format' => 'csv',
            'status' => 'completed',
            'storage_path' => 'student-exports/revoked.csv',
            'row_count' => 1,
            'completed_at' => now(),
            'expires_at' => now()->addDay(),
        ]);
        Storage::disk('local')->put($export->storage_path, 'STU-EXPORT-0001');
        $owner->campuses()->detach($campus);

        $this->actingAs($owner, 'web')
            ->get("/api/v1/admin/student-exports/{$export->id}/download")
            ->assertNotFound();
    }

    #[Group('TC-STU-008-P')]
    public function test_queued_export_job_stores_the_file_audits_completion_and_notifies_its_owner(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('local');
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $student = $this->student($campus);
        $export = StudentExport::query()->create([
            'created_by' => $registrar->id,
            'filters' => [],
            'columns' => ['student_number'],
            'format' => 'csv',
            'status' => 'queued',
        ]);
        Notification::fake();

        (new GenerateStudentExport($export->id))->handle(
            app(StudentExportGenerator::class),
            app(CampusAccess::class),
            app(AuditLogger::class),
        );

        $this->assertSame('completed', $export->fresh()->status);
        $this->assertSame(1, $export->fresh()->row_count);
        Storage::disk('local')->assertExists($export->fresh()->storage_path);
        $this->assertStringContainsString(
            $student->student_number,
            Storage::disk('local')->get($export->fresh()->storage_path),
        );
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'Students',
            'action' => 'exported',
            'entity_id' => $export->id,
        ]);
        Notification::assertSentTo(
            $registrar,
            StudentExportReadyNotification::class,
            fn (StudentExportReadyNotification $notification): bool => $notification->exportId === $export->id,
        );
    }

    private function student(Campus $campus): Student
    {
        $applicant = Applicant::factory()->create([
            'email' => fake()->unique()->safeEmail(),
            'campus_id' => $campus->id,
        ]);

        return Student::query()->create([
            'student_number' => 'STU-EXPORT-'.fake()->unique()->numerify('####'),
            'applicant_id' => $applicant->id,
            'campus_id' => $campus->id,
            'status' => Student::STATUS_ACTIVE,
        ]);
    }

    private function completedExport(User $owner): StudentExport
    {
        $export = StudentExport::query()->create([
            'created_by' => $owner->id,
            'filters' => [],
            'columns' => ['student_number'],
            'format' => 'csv',
            'status' => 'completed',
            'storage_path' => 'student-exports/export-'.$owner->id.'.csv',
            'row_count' => 1,
            'completed_at' => now(),
            'expires_at' => now()->addDay(),
        ]);
        Storage::disk('local')->put($export->storage_path, 'STU-EXPORT-0001');

        return $export;
    }

    private function createStudents(Campus $campus, int $count): void
    {
        $timestamp = now();

        foreach (array_chunk(range(1, $count), 500) as $numbers) {
            $applicants = array_map(fn (int $number): array => [
                'first_name' => 'Student',
                'last_name' => (string) $number,
                'email' => "student-export-{$number}@example.test",
                'campus_id' => $campus->id,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ], $numbers);
            DB::table('applicants')->insert($applicants);
        }

        $applicantIds = DB::table('applicants')
            ->where('email', 'like', 'student-export-%@example.test')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        foreach (array_chunk($applicantIds, 500) as $offset => $ids) {
            $students = array_map(fn (int $applicantId, int $index): array => [
                'student_number' => 'STU-EXPORT-'.str_pad((string) ($offset * 500 + $index + 1), 6, '0', STR_PAD_LEFT),
                'applicant_id' => $applicantId,
                'campus_id' => $campus->id,
                'status' => Student::STATUS_ACTIVE,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ], $ids, array_keys($ids));
            DB::table('students')->insert($students);
        }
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
}
