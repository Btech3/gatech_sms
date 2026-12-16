<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Models\AcademicClass;
use App\Models\Applicant;
use App\Models\AuditLog;
use App\Models\Campus;
use App\Models\ClassEnrollment;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\Enrollment;
use App\Models\Intake;
use App\Models\Role;
use App\Models\Room;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

class StudentManagementTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[Group('TC-STU-001-P')]
    public function test_lists_only_active_students_by_default_and_applies_status_and_reversed_name_search(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $activeStudent = $this->student($campus, [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada.lovelace@example.test',
        ]);
        $this->student($campus, [
            'first_name' => 'Grace',
            'last_name' => 'Hopper',
            'status' => Student::STATUS_WITHDRAWN,
        ]);

        $response = $this->actingAs($registrar, 'web')
            ->getJson('/api/v1/admin/students?search=lovelace%20ada')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $activeStudent->id)
            ->assertJsonPath('status_counts.all', 2)
            ->assertJsonPath('status_counts.active', 1)
            ->assertJsonPath('status_counts.withdrawn', 1);

        $this->assertCount(1, $response->json('data'));

        $this->actingAs($registrar, 'web')
            ->getJson('/api/v1/admin/students?status=all&search=hopper')
            ->assertOk()
            ->assertJsonPath('data.0.status', Student::STATUS_WITHDRAWN);
    }

    #[Group('TC-STU-001-P')]
    public function test_combines_course_and_class_filters_for_students_with_current_enrollments(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $category = CourseCategory::factory()->create();
        $course = Course::factory()->create(['category_id' => $category->id]);
        $intake = Intake::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $course->id,
        ]);
        $room = Room::factory()->create(['campus_id' => $campus->id]);
        $academicClass = AcademicClass::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'room_id' => $room->id,
        ]);
        $enrolledStudent = $this->student($campus);
        $this->student($campus);
        Enrollment::query()->create([
            'student_id' => $enrolledStudent->id,
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'status' => 'active',
        ]);
        ClassEnrollment::query()->create([
            'class_id' => $academicClass->id,
            'student_id' => $enrolledStudent->id,
            'status' => 'enrolled',
        ]);

        $this->actingAs($registrar, 'web')
            ->getJson("/api/v1/admin/students?status=all&course_id={$course->id}&class_id={$academicClass->id}")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $enrolledStudent->id);
    }

    #[Group('TC-STU-001-N')]
    public function test_rejects_filtering_by_a_cohort_that_does_not_exist(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);

        $this->actingAs($registrar, 'web')
            ->getJson('/api/v1/admin/students?cohort_id=1')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cohort_id']);
    }

    #[Group('TC-STU-001-N')]
    public function test_student_list_and_creation_require_their_permissions(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($user, 'web')
            ->getJson('/api/v1/admin/students')
            ->assertForbidden();

        $student = $this->student($campus);
        $this->actingAs($user, 'web')
            ->getJson("/api/v1/admin/students/{$student->id}")
            ->assertForbidden();

        $this->actingAs($user, 'web')
            ->postJson('/api/v1/admin/students', $this->studentPayload($campus))
            ->assertForbidden();

        $this->assertDatabaseCount('students', 1);
    }

    #[Group('TC-STU-006-P')]
    public function test_returns_the_campus_scoped_student_profile_with_groups(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $student = $this->student($campus, [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
        ]);

        $this->actingAs($registrar, 'web')
            ->getJson("/api/v1/admin/students/{$student->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $student->id)
            ->assertJsonPath('data.student_number', $student->student_number)
            ->assertJsonPath('data.name', 'Ada Lovelace')
            ->assertJsonPath('data.groups', []);
    }

    #[Group('TC-STU-002-P')]
    public function test_searches_student_number_phone_email_and_case_insensitive_name(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $student = $this->student($campus, [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada.lovelace@example.test',
            'phone' => '+1 555 123 4567',
        ]);

        $this->actingAs($registrar, 'web')
            ->getJson('/api/v1/admin/students?search=ADA')
            ->assertOk()
            ->assertJsonPath('data.0.id', $student->id);

        $this->actingAs($registrar, 'web')
            ->getJson('/api/v1/admin/students?search=555%20123')
            ->assertOk()
            ->assertJsonPath('data.0.id', $student->id);

        $this->actingAs($registrar, 'web')
            ->getJson('/api/v1/admin/students?search='.urlencode($student->student_number))
            ->assertOk()
            ->assertJsonPath('data.0.id', $student->id);

        $this->actingAs($registrar, 'web')
            ->getJson('/api/v1/admin/students?search=ada.lovelace%40example.test')
            ->assertOk()
            ->assertJsonPath('data.0.id', $student->id);
    }

    #[Group('TC-STU-003-P')]
    public function test_registers_a_walk_in_student_with_generated_number_and_audit_entry(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $this->travelTo('2026-04-15 10:00:00');

        $response = $this->actingAs($registrar, 'web')
            ->postJson('/api/v1/admin/students', $this->studentPayload($campus))
            ->assertCreated()
            ->assertJsonPath('data.student_number', 'STU-2026-0001')
            ->assertJsonPath('data.status', Student::STATUS_ACTIVE)
            ->assertJsonPath('data.email', null);

        $student = Student::query()->findOrFail($response->json('data.id'));

        $this->assertModelExists($student);
        $this->assertDatabaseHas('applicants', [
            'id' => $student->applicant_id,
            'gender' => 'female',
            'email' => null,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'Students',
            'action' => 'created',
            'entity_type' => 'student',
            'entity_id' => $student->id,
        ]);
        $this->assertSame(
            route('api.v1.admin.students.show', $student),
            $response->json('profile_url'),
        );
    }

    #[Group('TC-STU-003-N')]
    public function test_requires_guardian_details_for_a_student_under_eighteen(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);

        $this->actingAs($registrar, 'web')
            ->postJson('/api/v1/admin/students', $this->studentPayload($campus, [
                'date_of_birth' => '2012-04-15',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['guardian_name', 'guardian_phone']);

        $this->assertDatabaseCount('students', 0);
    }

    #[Group('TC-STU-003-N')]
    public function test_rejects_malformed_email_and_phone_values(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);

        $this->actingAs($registrar, 'web')
            ->postJson('/api/v1/admin/students', $this->studentPayload($campus, [
                'email' => 'not-an-email',
                'phone' => 'letters-only',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'phone']);

        $this->assertDatabaseCount('students', 0);
    }

    #[Group('TC-STU-003-N')]
    public function test_returns_duplicate_warning_with_visible_student_link_instead_of_creating_a_second_record(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $existing = $this->student($campus, ['email' => 'existing@example.test']);

        $this->actingAs($registrar, 'web')
            ->postJson('/api/v1/admin/students', $this->studentPayload($campus, [
                'email' => 'EXISTING@example.test',
            ]))
            ->assertConflict()
            ->assertJsonPath('duplicate_student.id', $existing->id)
            ->assertJsonPath('duplicate_student.student_number', $existing->student_number);

        $this->assertDatabaseCount('students', 1);
    }

    #[Group('TC-STU-003-N')]
    public function test_returns_duplicate_warning_for_matching_phone_and_date_of_birth(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $existing = $this->student($campus, [
            'phone' => '+1 555 123 4567',
            'date_of_birth' => '2000-12-10',
        ]);

        $this->actingAs($registrar, 'web')
            ->postJson('/api/v1/admin/students', $this->studentPayload($campus))
            ->assertConflict()
            ->assertJsonPath('duplicate_student.id', $existing->id);

        $this->assertDatabaseCount('students', 1);
    }

    #[Group('TC-STU-003-N')]
    public function test_does_not_disclose_a_duplicate_student_outside_the_actors_campus_scope(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $otherCampus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $this->student($otherCampus, ['email' => 'private.student@example.test']);

        $this->actingAs($registrar, 'web')
            ->postJson('/api/v1/admin/students', $this->studentPayload($campus, [
                'email' => 'private.student@example.test',
            ]))
            ->assertConflict()
            ->assertJsonPath('duplicate_student', null);

        $this->assertDatabaseCount('students', 1);
    }

    #[Group('TC-STU-006-P')]
    public function test_updates_personal_details_and_records_old_and_new_values(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $student = $this->student($campus, ['phone' => '08012345678']);

        $this->actingAs($registrar, 'web')
            ->patchJson("/api/v1/admin/students/{$student->id}", [
                'expected_updated_at' => $student->updated_at->toIso8601String(),
                'phone' => '+1 555 222 3344',
            ])
            ->assertOk()
            ->assertJsonPath('data.student_number', $student->student_number)
            ->assertJsonPath('data.phone', '+1 555 222 3344');

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'Students',
            'action' => 'updated',
            'entity_type' => 'student',
            'entity_id' => $student->id,
        ]);
        $auditLog = AuditLog::query()
            ->where('entity_type', 'student')
            ->where('entity_id', $student->id)
            ->where('action', 'updated')
            ->firstOrFail();
        $this->assertSame('08012345678', $auditLog->before_values['phone']);
        $this->assertSame('+1 555 222 3344', $auditLog->after_values['phone']);
        $this->assertSame('+1 555 222 3344', $student->fresh()->applicant->phone);
    }

    #[Group('TC-STU-006-N')]
    public function test_rejects_a_stale_personal_data_update_without_writing_changes(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $student = $this->student($campus, ['phone' => '08012345678']);
        $expectedUpdatedAt = $student->updated_at->toIso8601String();
        $this->travel(1)->seconds();
        $student->touch();

        $this->actingAs($registrar, 'web')
            ->patchJson("/api/v1/admin/students/{$student->id}", [
                'expected_updated_at' => $expectedUpdatedAt,
                'phone' => '+1 555 222 3344',
            ])
            ->assertConflict();

        $this->assertSame('08012345678', $student->fresh()->applicant->phone);
        $this->assertDatabaseMissing('audit_logs', [
            'module' => 'Students',
            'action' => 'updated',
            'entity_type' => 'student',
            'entity_id' => $student->id,
        ]);
    }

    #[Group('TC-STU-006-N')]
    public function test_successful_profile_edit_invalidates_the_previous_concurrency_timestamp(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $student = $this->student($campus, ['phone' => '08012345678']);
        $previousUpdatedAt = $student->updated_at->toIso8601String();
        $this->travel(1)->seconds();

        $this->actingAs($registrar, 'web')
            ->patchJson("/api/v1/admin/students/{$student->id}", [
                'expected_updated_at' => $previousUpdatedAt,
                'phone' => '+1 555 222 3344',
            ])
            ->assertOk()
            ->assertJsonPath('data.phone', '+1 555 222 3344')
            ->assertJsonPath('data.updated_at', now()->toIso8601String());

        $this->actingAs($registrar, 'web')
            ->patchJson("/api/v1/admin/students/{$student->id}", [
                'expected_updated_at' => $previousUpdatedAt,
                'phone' => '+1 555 333 4455',
            ])
            ->assertConflict();

        $this->assertSame('+1 555 222 3344', $student->fresh()->applicant->phone);
    }

    #[Group('TC-STU-006-N')]
    public function test_requires_expected_updated_at_before_updating_student_details(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $student = $this->student($campus, ['phone' => '08012345678']);

        $this->actingAs($registrar, 'web')
            ->patchJson("/api/v1/admin/students/{$student->id}", [
                'phone' => '+1 555 222 3344',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['expected_updated_at']);

        $this->assertSame('08012345678', $student->fresh()->applicant->phone);
        $this->assertDatabaseMissing('audit_logs', [
            'module' => 'Students',
            'action' => 'updated',
            'entity_type' => 'student',
            'entity_id' => $student->id,
        ]);
    }

    #[Group('TC-STU-006-N')]
    public function test_hides_student_records_from_users_without_campus_access(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $otherCampus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $student = $this->student($otherCampus);

        $this->actingAs($registrar, 'web')
            ->getJson("/api/v1/admin/students/{$student->id}")
            ->assertNotFound();

        $this->actingAs($registrar, 'web')
            ->patchJson("/api/v1/admin/students/{$student->id}", ['phone' => '08012345678'])
            ->assertNotFound();
    }

    #[Group('TC-STU-010-P')]
    public function test_withdrawal_ends_active_class_enrollment_and_flags_finance_review(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $student = $this->student($campus);
        $class = AcademicClass::factory()->create(['campus_id' => $campus->id]);
        $classEnrollment = ClassEnrollment::query()->create([
            'class_id' => $class->id,
            'student_id' => $student->id,
            'status' => 'enrolled',
        ]);
        $courseEnrollment = Enrollment::query()->create([
            'student_id' => $student->id,
            'course_id' => $class->course_id,
            'intake_id' => $class->intake_id,
            'status' => 'active',
        ]);

        $this->actingAs($registrar, 'web')
            ->patchJson("/api/v1/admin/students/{$student->id}/status", [
                'status' => Student::STATUS_WITHDRAWN,
                'reason' => 'Family relocation',
                'effective_on' => '2026-05-01',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', Student::STATUS_WITHDRAWN);

        $this->assertDatabaseHas('class_enrollments', [
            'id' => $classEnrollment->id,
            'status' => 'withdrawn',
            'effective_on' => '2026-05-01 00:00:00',
        ]);
        $this->assertDatabaseHas('class_enrollment_history', [
            'class_enrollment_id' => $classEnrollment->id,
            'action' => 'withdrawn',
            'changed_by' => $registrar->id,
        ]);
        $this->assertDatabaseHas('enrollments', [
            'id' => $courseEnrollment->id,
            'status' => 'withdrawn',
        ]);
        $this->assertDatabaseHas('students', [
            'id' => $student->id,
            'finance_review_required' => true,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'Students',
            'action' => 'status_changed',
            'entity_type' => 'student',
            'entity_id' => $student->id,
        ]);
    }

    #[Group('TC-STU-010-N')]
    public function test_rejects_status_change_without_reason_and_disallows_reactivating_withdrawn_students(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $activeStudent = $this->student($campus);
        $withdrawnStudent = $this->student($campus, ['status' => Student::STATUS_WITHDRAWN]);

        $this->actingAs($registrar, 'web')
            ->patchJson("/api/v1/admin/students/{$activeStudent->id}/status", [
                'status' => Student::STATUS_WITHDRAWN,
                'effective_on' => '2026-05-01',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);

        $this->actingAs($registrar, 'web')
            ->patchJson("/api/v1/admin/students/{$withdrawnStudent->id}/status", [
                'status' => Student::STATUS_ACTIVE,
                'reason' => 'Request to return',
                'effective_on' => '2026-05-02',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->assertSame(Student::STATUS_WITHDRAWN, $withdrawnStudent->fresh()->status);
    }

    #[Group('TC-STU-010-P')]
    public function test_academy_head_can_reactivate_a_withdrawn_student_with_audited_approval_reason(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $academyHead = $this->academyHeadAt($campus);
        $student = $this->student($campus, ['status' => Student::STATUS_WITHDRAWN]);
        $student->forceFill(['finance_review_required' => true])->save();

        $this->actingAs($academyHead, 'web')
            ->postJson("/api/v1/admin/students/{$student->id}/reactivation", [
                'reason' => 'Academy Head approved return after review.',
                'effective_on' => '2026-06-01',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', Student::STATUS_ACTIVE);

        $this->assertDatabaseHas('students', [
            'id' => $student->id,
            'status' => Student::STATUS_ACTIVE,
            'finance_review_required' => true,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $academyHead->id,
            'module' => 'Students',
            'action' => 'student_reactivated',
            'entity_type' => 'student',
            'entity_id' => $student->id,
            'before_values->status' => Student::STATUS_WITHDRAWN,
            'after_values->approval_reason' => 'Academy Head approved return after review.',
        ]);
    }

    #[Group('TC-STU-010-N')]
    public function test_withdrawn_student_reactivation_requires_academy_head_permission(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $registrar = $this->registrarAt($campus);
        $withdrawnStudent = $this->student($campus, ['status' => Student::STATUS_WITHDRAWN]);

        $this->actingAs($registrar, 'web')
            ->postJson("/api/v1/admin/students/{$withdrawnStudent->id}/reactivation", [
                'reason' => 'Approved return.',
                'effective_on' => '2026-06-01',
            ])
            ->assertForbidden();

        $this->assertSame(Student::STATUS_WITHDRAWN, $withdrawnStudent->fresh()->status);
    }

    #[Group('TC-STU-010-N')]
    public function test_only_withdrawn_students_can_be_reactivated(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $academyHead = $this->academyHeadAt($campus);
        $activeStudent = $this->student($campus);

        $this->actingAs($academyHead, 'web')
            ->postJson("/api/v1/admin/students/{$activeStudent->id}/reactivation", [
                'reason' => 'Approved return.',
                'effective_on' => '2026-06-01',
            ])
            ->assertConflict();

        $this->assertSame(Student::STATUS_ACTIVE, $activeStudent->fresh()->status);
    }

    #[Group('TC-STU-010-N')]
    public function test_withdrawn_student_reactivation_requires_a_reason_and_effective_date(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $academyHead = $this->academyHeadAt($campus);
        $student = $this->student($campus, ['status' => Student::STATUS_WITHDRAWN]);

        $this->actingAs($academyHead, 'web')
            ->postJson("/api/v1/admin/students/{$student->id}/reactivation", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason', 'effective_on']);

        $this->assertSame(Student::STATUS_WITHDRAWN, $student->fresh()->status);
    }

    /**
     * @return array<string, mixed>
     */
    private function studentPayload(Campus $campus, array $overrides = []): array
    {
        return array_merge([
            'campus_id' => $campus->id,
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'date_of_birth' => '2000-12-10',
            'gender' => 'female',
            'phone' => '+1 555 123 4567',
            'email' => null,
        ], $overrides);
    }

    private function student(Campus $campus, array $overrides = []): Student
    {
        $applicantAttributes = array_merge([
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => fake()->unique()->numerify('##########'),
            'date_of_birth' => '2000-01-01',
            'gender' => 'female',
            'campus_id' => $campus->id,
        ], Arr::only($overrides, [
            'first_name',
            'last_name',
            'email',
            'phone',
            'date_of_birth',
            'gender',
        ]));
        $applicant = Applicant::factory()->create($applicantAttributes);

        return Student::query()->create([
            'student_number' => 'STU-2026-'.str_pad((string) fake()->unique()->numberBetween(1000, 9999), 4, '0', STR_PAD_LEFT),
            'applicant_id' => $applicant->id,
            'campus_id' => $campus->id,
            'status' => $overrides['status'] ?? Student::STATUS_ACTIVE,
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

    private function academyHeadAt(Campus $campus): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $role = Role::query()->where('name', 'Academy Head')->firstOrFail();
        $user->roles()->attach($role);
        $user->campuses()->attach($campus, ['is_primary' => true]);

        return $user;
    }
}
