<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Models\AcademicClass;
use App\Models\Applicant;
use App\Models\Campus;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\Intake;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Room;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

class AcademicDeliveryTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[Group('TC-CRS-001-P')]
    #[Group('TC-CRS-001-N')]
    public function test_course_category_create_publish_and_duplicate_validation(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');

        $category = $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/course-categories', ['name' => 'Information Technology'])
            ->assertCreated()
            ->json('data');

        $courseResponse = $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/courses', [
                'category_id' => $category['id'],
                'code' => 'DA-101',
                'name' => 'Data Analytics',
                'description' => 'Introductory data analytics',
                'duration_months' => 3,
                'duration_unit' => 'months',
                'delivery_mode' => 'onsite',
                'default_capacity' => 25,
                'currency' => 'USD',
            ])
            ->assertCreated();

        $course = Course::query()->findOrFail($courseResponse->json('data.id'));
        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/courses/{$course->id}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/courses', [
                'category_id' => $category['id'],
                'code' => 'DA-101',
                'name' => 'Duplicate',
                'duration_months' => 3,
                'duration_unit' => 'months',
                'delivery_mode' => 'onsite',
                'default_capacity' => 25,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);
    }

    #[Group('TC-CLS-001-P')]
    #[Group('TC-CLS-004-P')]
    #[Group('TC-CLS-004-N')]
    public function test_class_creation_and_full_capacity_block(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $campus = Campus::factory()->create();
        $room = Room::factory()->create(['campus_id' => $campus->id, 'capacity' => 20]);
        $category = CourseCategory::factory()->create();
        $course = Course::factory()->create([
            'category_id' => $category->id,
            'status' => 'active',
            'is_active' => true,
            'default_capacity' => 20,
        ]);
        $intake = Intake::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $course->id,
        ]);

        $classResponse = $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/classes', [
                'campus_id' => $campus->id,
                'course_id' => $course->id,
                'intake_id' => $intake->id,
                'room_id' => $room->id,
                'name' => 'Data Analytics January',
                'delivery_mode' => 'onsite',
                'starts_on' => '2027-01-05',
                'ends_on' => '2027-03-30',
                'capacity' => 1,
            ])
            ->assertCreated();

        $academicClass = AcademicClass::query()->findOrFail($classResponse->json('data.id'));
        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/classes/{$academicClass->id}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', 'upcoming');

        $studentOne = $this->studentForCampus($campus);
        $studentTwo = $this->studentForCampus($campus);

        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/class-enrollments', [
                'class_id' => $academicClass->id,
                'student_id' => $studentOne->id,
            ])
            ->assertCreated();

        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/class-enrollments', [
                'class_id' => $academicClass->id,
                'student_id' => $studentTwo->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['class_id']);

        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/class-enrollments', [
                'class_id' => $academicClass->id,
                'student_id' => $studentOne->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['student_id']);

        $this->assertDatabaseHas('class_enrollments', [
            'class_id' => $academicClass->id,
            'student_id' => $studentOne->id,
            'status' => 'enrolled',
        ]);
    }

    #[Group('TC-SCH-001-P')]
    #[Group('TC-ATT-001-P')]
    #[Group('TC-PAY-001-P')]
    #[Group('DSH-001-P')]
    public function test_schedule_attendance_payment_and_dashboard_return_real_records(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $campus = Campus::factory()->create();
        $room = Room::factory()->create(['campus_id' => $campus->id]);
        $category = CourseCategory::factory()->create();
        $course = Course::factory()->create(['category_id' => $category->id, 'status' => 'active', 'is_active' => true]);
        $intake = Intake::factory()->create(['campus_id' => $campus->id, 'course_id' => $course->id]);
        $academicClass = AcademicClass::query()->create([
            'campus_id' => $campus->id,
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'room_id' => $room->id,
            'code' => 'SCH-TEST-A',
            'name' => 'Schedule Test',
            'delivery_mode' => 'onsite',
            'starts_on' => '2027-01-05',
            'ends_on' => '2027-01-30',
            'capacity' => 20,
            'status' => 'active',
        ]);
        $student = $this->studentForCampus($campus);

        $sessionResponse = $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/scheduled-sessions', [
                'class_id' => $academicClass->id,
                'room_id' => $room->id,
                'title' => 'Lesson One',
                'starts_at' => '2027-01-05 09:00:00',
                'ends_at' => '2027-01-05 10:00:00',
            ])
            ->assertCreated();

        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/scheduled-sessions/'.$sessionResponse->json('data.id').'/attendance', [
                'records' => [
                    ['student_id' => $student->id, 'status' => 'present'],
                ],
                'lock' => false,
            ])
            ->assertOk();

        $administrator->roles()->first()->permissions()->syncWithoutDetaching(
            Permission::query()->where('name', 'Payments.Record')->firstOrFail()->id,
        );
        $paymentResponse = $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/payments', [
                'student_id' => $student->id,
                'amount' => 100,
                'currency' => 'USD',
                'method' => 'cash',
                'reference' => 'TEST-001',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('payments', [
            'id' => $paymentResponse->json('data.id'),
            'student_id' => $student->id,
            'status' => 'completed',
        ]);

        $this->actingAs($administrator, 'web')
            ->getJson('/api/v1/admin/dashboard')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'kpis',
                    'today',
                    'attendance',
                    'recent_admissions',
                    'payments',
                    'quick_actions',
                ],
            ]);
    }

    private function studentForCampus(Campus $campus): Student
    {
        $applicant = Applicant::factory()->create(['campus_id' => $campus->id]);

        return Student::query()->create([
            'student_number' => 'STU-'.fake()->unique()->numerify('######'),
            'applicant_id' => $applicant->id,
            'campus_id' => $campus->id,
            'status' => 'active',
        ]);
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
