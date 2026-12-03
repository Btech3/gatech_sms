<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Models\AcademicClass;
use App\Models\AcademicSession;
use App\Models\Applicant;
use App\Models\AttendanceRecord;
use App\Models\Campus;
use App\Models\ClassEnrollment;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\Enrollment;
use App\Models\Instructor;
use App\Models\Intake;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Room;
use App\Models\ScheduledSession;
use App\Models\Student;
use App\Models\SystemSetting;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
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
                'duration_value' => 12,
                'duration_unit' => 'months',
                'delivery_mode' => 'onsite',
                'default_capacity' => 25,
                'currency' => 'USD',
            ])
            ->assertCreated();

        $course = Course::query()->findOrFail($courseResponse->json('data.id'));
        $duplicateNameResponse = $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/courses', [
                'category_id' => $category['id'],
                'code' => 'DA-102',
                'name' => 'data ANALYTICS',
                'duration_value' => 12,
                'duration_unit' => 'months',
                'delivery_mode' => 'onsite',
                'default_capacity' => 25,
            ])
            ->assertCreated();
        $this->assertTrue($duplicateNameResponse->json('duplicate_course_name_warning'));

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/courses/{$course->id}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/courses', [
                'category_id' => $category['id'],
                'code' => 'DA-101',
                'name' => 'Duplicate',
                'duration_value' => 12,
                'duration_unit' => 'months',
                'delivery_mode' => 'onsite',
                'default_capacity' => 25,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);
    }

    #[Group('TC-CRS-005-P')]
    #[Group('TC-CRS-005-N')]
    public function test_course_duration_changes_with_active_classes_require_impact_confirmation(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $course = Course::factory()->create(['duration_value' => 12, 'duration_unit' => 'months']);
        AcademicClass::factory()->create([
            'course_id' => $course->id,
            'status' => 'active',
        ]);

        $this->actingAs($administrator, 'web')
            ->patchJson("/api/v1/admin/courses/{$course->id}", ['duration_value' => 18])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['confirm_impact']);
        $this->assertSame(12, $course->fresh()->duration_value);

        $this->actingAs($administrator, 'web')
            ->patchJson("/api/v1/admin/courses/{$course->id}", [
                'duration_value' => 18,
                'confirm_impact' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.duration_value', 18);
    }

    #[Group('TC-CRS-002-P')]
    #[Group('TC-CRS-002-N')]
    public function test_fee_versions_require_effective_dates_and_matching_intakes(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $course = Course::factory()->create();
        $otherCourseIntake = Intake::factory()->create();

        $this->actingAs($administrator, 'web')
            ->putJson("/api/v1/admin/courses/{$course->id}/fees", [
                'intake_id' => $otherCourseIntake->id,
                'effective_on' => today()->toDateString(),
                'currency' => 'USD',
                'components' => [['name' => 'Tuition', 'amount' => 100]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['intake_id']);

        $this->actingAs($administrator, 'web')
            ->putJson("/api/v1/admin/courses/{$course->id}/fees", [
                'currency' => 'USD',
                'components' => [['name' => 'Tuition', 'amount' => 100]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['effective_on']);

        $this->actingAs($administrator, 'web')
            ->putJson("/api/v1/admin/courses/{$course->id}/fees", [
                'effective_on' => today()->toDateString(),
                'currency' => 'USD',
                'components' => [['name' => 'Tuition', 'amount' => 100]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.effective_on', today()->toDateString());
    }

    #[Group('TC-CRS-004-P')]
    public function test_course_detail_returns_active_class_count_and_effective_mandatory_fee_total(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $course = Course::factory()->create(['currency' => 'USD']);
        AcademicClass::factory()->create([
            'course_id' => $course->id,
            'status' => 'active',
        ]);
        AcademicClass::factory()->create([
            'course_id' => $course->id,
            'status' => 'completed',
        ]);

        $this->actingAs($administrator, 'web')
            ->putJson("/api/v1/admin/courses/{$course->id}/fees", [
                'effective_on' => today()->toDateString(),
                'currency' => 'USD',
                'components' => [
                    ['name' => 'Tuition', 'amount' => 150, 'is_mandatory' => true],
                    ['name' => 'Registration', 'amount' => 25, 'is_mandatory' => true],
                    ['name' => 'Optional materials', 'amount' => 50, 'is_mandatory' => false],
                ],
            ])
            ->assertCreated();

        $this->actingAs($administrator, 'web')
            ->getJson("/api/v1/admin/courses?search={$course->code}")
            ->assertOk()
            ->assertJsonPath('data.data.0.code', $course->code)
            ->assertJsonPath('data.data.0.classes_count', 2)
            ->assertJsonPath('data.data.0.active_classes_count', 1)
            ->assertJsonPath('data.data.0.total_fee', '175.00')
            ->assertJsonPath('data.data.0.fee_currency', 'USD');

        $this->actingAs($administrator, 'web')
            ->getJson("/api/v1/admin/courses/{$course->id}")
            ->assertOk()
            ->assertJsonPath('data.classes_count', 2)
            ->assertJsonPath('data.active_classes_count', 1)
            ->assertJsonPath('data.total_fee', '175.00')
            ->assertJsonPath('data.fee_currency', 'USD')
            ->assertJsonPath('data.fee_components.0.name', 'Tuition')
            ->assertJsonPath('data.fee_components.1.amount', '25.00');
    }

    #[Group('TC-CRS-004-N')]
    public function test_course_catalogue_search_returns_no_results_when_nothing_matches(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        Course::factory()->create(['code' => 'DA-101', 'name' => 'Data Analytics']);

        $this->actingAs($administrator, 'web')
            ->getJson('/api/v1/admin/courses?search=zzzz')
            ->assertOk()
            ->assertJsonCount(0, 'data.data');
    }

    #[Group('TC-CRS-003-P')]
    #[Group('TC-CRS-003-N')]
    public function test_class_enrollment_requires_a_permission_and_reason_to_override_hard_prerequisites(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $campus = Campus::factory()->create();
        $course = Course::factory()->create();
        $requiredCourse = Course::factory()->create();
        $course->prerequisites()->create([
            'prerequisite_course_id' => $requiredCourse->id,
            'severity' => 'hard',
        ]);
        $intake = Intake::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $course->id,
        ]);
        $room = Room::factory()->create(['campus_id' => $campus->id]);
        $academicClass = $this->classForCourse($campus, $room, $course, $intake, 'PREREQUISITE-OVERRIDE');
        $student = $this->studentForCampus($campus);
        Enrollment::query()->create([
            'student_id' => $student->id,
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'status' => 'active',
        ]);

        $administrator->roles()->firstOrFail()->permissions()->detach(
            Permission::query()->where('name', 'Courses.OverridePrerequisites')->firstOrFail()->id,
        );
        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/class-enrollments', [
                'class_id' => $academicClass->id,
                'student_id' => $student->id,
                'prerequisite_override_reason' => 'Approved equivalency.',
            ])
            ->assertForbidden();

        $administrator->roles()->firstOrFail()->permissions()->attach(
            Permission::query()->where('name', 'Courses.OverridePrerequisites')->firstOrFail()->id,
        );
        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/class-enrollments', [
                'class_id' => $academicClass->id,
                'student_id' => $student->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['student_id']);

        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/class-enrollments', [
                'class_id' => $academicClass->id,
                'student_id' => $student->id,
                'prerequisite_override_reason' => 'Approved equivalency.',
            ])
            ->assertCreated()
            ->assertJsonPath('prerequisite_override_used', true);

        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'class_enrollment',
            'action' => 'enrolled',
            'after_values->prerequisite_override_reason' => 'Approved equivalency.',
        ]);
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
        foreach ([$studentOne, $studentTwo] as $student) {
            Enrollment::query()->create([
                'student_id' => $student->id,
                'course_id' => $course->id,
                'intake_id' => $intake->id,
                'status' => 'active',
            ]);
        }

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

    #[Group('TC-SCH-002-P')]
    #[Group('TC-SCH-002-N')]
    #[Group('TC-ATT-001-P')]
    #[Group('TC-ATT-001-N')]
    #[Group('TC-ATT-003-P')]
    #[Group('TC-ATT-003-N')]
    #[Group('TC-SCH-004-N')]
    #[Group('TC-SCH-004-N')]
    #[Group('TC-CLS-010-P')]
    #[Group('TC-CLS-010-N')]
    #[Group('TC-PAY-004-P')]
    #[Group('TC-PAY-004-N')]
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
            'starts_on' => now()->subDay()->toDateString(),
            'ends_on' => now()->addDay()->toDateString(),
            'capacity' => 20,
            'status' => 'active',
        ]);
        $academicSession = AcademicSession::factory()->create([
            'starts_on' => '2027-01-01',
            'ends_on' => '2027-12-31',
            'is_current' => true,
        ]);
        $intake->update(['academic_session_id' => $academicSession->id]);
        $student = $this->studentForCampus($campus);
        Enrollment::query()->create([
            'student_id' => $student->id,
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'status' => 'active',
        ]);
        ClassEnrollment::query()->create([
            'class_id' => $academicClass->id,
            'student_id' => $student->id,
            'status' => 'enrolled',
        ]);

        $sessionStartsAt = now()->subHours(2);
        $sessionEndsAt = now()->subHour();
        $sessionResponse = $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/scheduled-sessions', [
                'class_id' => $academicClass->id,
                'room_id' => $room->id,
                'title' => 'Lesson One',
                'starts_at' => $sessionStartsAt->toDateTimeString(),
                'ends_at' => $sessionEndsAt->toDateTimeString(),
            ])
            ->assertCreated();

        $sessionId = $sessionResponse->json('data.id');
        $futureSessionResponse = $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/scheduled-sessions', [
                'class_id' => $academicClass->id,
                'room_id' => $room->id,
                'title' => 'Future Lesson',
                'starts_at' => now()->addHour()->toDateTimeString(),
                'ends_at' => now()->addHours(2)->toDateTimeString(),
            ])
            ->assertCreated();
        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/scheduled-sessions/'.$futureSessionResponse->json('data.id').'/attendance', [
                'records' => [
                    ['student_id' => $student->id, 'status' => 'present'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['session']);
        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/scheduled-sessions/'.$futureSessionResponse->json('data.id').'/cancel', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);
        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/scheduled-sessions/'.$futureSessionResponse->json('data.id').'/cancel', [
                'reason' => 'Room unavailable.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        DB::table('system_settings')->insert([
            'key' => 'attendance.marking_window_minutes',
            'group' => 'General',
            'value' => json_encode(1),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/scheduled-sessions/{$sessionId}/attendance", [
                'records' => [
                    ['student_id' => $student->id, 'status' => 'present'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['session']);
        SystemSetting::query()->where('key', 'attendance.marking_window_minutes')->delete();

        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/scheduled-sessions', [
                'class_id' => $academicClass->id,
                'room_id' => $room->id,
                'title' => 'Overlapping Lesson',
                'starts_at' => $sessionStartsAt->copy()->addMinutes(30)->toDateTimeString(),
                'ends_at' => $sessionEndsAt->copy()->addMinutes(30)->toDateTimeString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['starts_at']);

        $notEnrolledStudent = $this->studentForCampus($campus);
        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/scheduled-sessions/{$sessionId}/attendance", [
                'records' => [
                    ['student_id' => $student->id, 'status' => 'present'],
                    ['student_id' => $notEnrolledStudent->id, 'status' => 'present'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['records']);

        $this->assertDatabaseMissing('attendance_records', [
            'scheduled_session_id' => $sessionId,
            'student_id' => $student->id,
        ]);

        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/scheduled-sessions/'.$sessionResponse->json('data.id').'/attendance', [
                'records' => [
                    ['student_id' => $student->id, 'status' => 'present'],
                ],
            ])
            ->assertOk();

        $attendance = AttendanceRecord::query()
            ->where('scheduled_session_id', $sessionId)
            ->where('student_id', $student->id)
            ->firstOrFail();
        $this->assertNotNull($attendance->locked_at);

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/scheduled-sessions/{$sessionId}/attendance", [
                'records' => [
                    ['student_id' => $student->id, 'status' => 'absent'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['records']);

        $this->actingAs($administrator, 'web')
            ->patchJson("/api/v1/admin/scheduled-sessions/{$sessionId}/attendance/{$attendance->id}", [
                'status' => 'absent',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);

        $this->actingAs($administrator, 'web')
            ->patchJson("/api/v1/admin/scheduled-sessions/{$sessionId}/attendance/{$attendance->id}", [
                'status' => 'late',
                'reason' => 'Instructor submitted a correction.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'late');

        $this->assertDatabaseHas('attendance_records', [
            'id' => $attendance->id,
            'status' => 'late',
            'reason' => 'Instructor submitted a correction.',
        ]);
        $this->actingAs($administrator, 'web')
            ->get("/api/v1/admin/attendance/export?class_id={$academicClass->id}&session_id={$sessionId}")
            ->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename=attendance.csv');
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'Attendance',
            'action' => 'exported',
            'entity_type' => 'attendance_export',
        ]);
        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/scheduled-sessions/{$sessionId}/cancel", [
                'reason' => 'Incorrect session.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['session']);

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/classes/{$academicClass->id}/close")
            ->assertUnprocessable();

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/scheduled-sessions/{$sessionId}/complete")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');
        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/classes/{$academicClass->id}/close")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $administrator->roles()->first()->permissions()->syncWithoutDetaching(
            Permission::query()->where('name', 'Payments.Record')->firstOrFail()->id,
        );
        $invoice = Invoice::query()->create([
            'invoice_number' => 'INV-TEST-001',
            'student_id' => $student->id,
            'class_id' => $academicClass->id,
            'currency' => 'USD',
            'total_amount' => 100,
            'paid_amount' => 0,
            'status' => 'issued',
            'issued_at' => now(),
        ]);
        $paymentResponse = $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/payments', [
                'student_id' => $student->id,
                'amount' => 40,
                'currency' => 'USD',
                'method' => 'bank_transfer',
                'payment_date' => now()->toDateString(),
                'invoice_id' => $invoice->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reference']);
        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/payments', [
                'student_id' => $student->id,
                'amount' => 40,
                'currency' => 'USD',
                'method' => 'cash',
                'payment_date' => now()->addDay()->toDateString(),
                'invoice_id' => $invoice->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payment_date']);
        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/payments', [
                'student_id' => $student->id,
                'amount' => 101,
                'currency' => 'USD',
                'method' => 'cash',
                'payment_date' => now()->toDateString(),
                'invoice_id' => $invoice->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount']);
        $this->assertDatabaseCount('payments', 0);

        $paymentResponse = $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/payments', [
                'student_id' => $student->id,
                'amount' => 40,
                'currency' => 'usd',
                'method' => 'Bank Transfer',
                'reference' => 'TEST-001',
                'payment_date' => now()->toDateString(),
                'invoice_id' => $invoice->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.method', 'bank_transfer');

        $this->assertDatabaseHas('payments', [
            'id' => $paymentResponse->json('data.id'),
            'student_id' => $student->id,
            'status' => 'completed',
        ]);
        $this->assertDatabaseHas('invoices', [
            'id' => $invoice->id,
            'paid_amount' => 40,
            'status' => 'partial',
        ]);
        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/admin/payments', [
                'student_id' => $student->id,
                'amount' => 10,
                'currency' => 'USD',
                'method' => 'bank_transfer',
                'reference' => 'TEST-001',
                'payment_date' => now()->toDateString(),
                'invoice_id' => $invoice->id,
            ])
            ->assertCreated()
            ->assertJsonPath('warnings.0', 'A payment with this student, method, and reference already exists.');

        $this->actingAs($administrator, 'web')
            ->getJson('/api/v1/admin/dashboard')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'kpis',
                    'today',
                    'attendance',
                    'recent_admissions',
                    'quick_actions',
                ],
            ])
            ->assertJsonMissingPath('data.payments');

    }

    #[Group('DSH-005-P')]
    public function test_finance_dashboard_returns_only_data_in_the_users_campus_scope(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $course = Course::factory()->create();
        $academicSession = AcademicSession::factory()->create([
            'starts_on' => '2027-01-01',
            'ends_on' => '2027-12-31',
            'is_current' => true,
        ]);
        $intake = Intake::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $course->id,
            'academic_session_id' => $academicSession->id,
        ]);
        $student = $this->studentForCampus($campus);
        Enrollment::query()->create([
            'student_id' => $student->id,
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'status' => 'active',
        ]);
        Invoice::query()->create([
            'invoice_number' => 'INV-DASHBOARD-001',
            'student_id' => $student->id,
            'currency' => 'USD',
            'total_amount' => 100,
            'paid_amount' => 0,
            'status' => 'issued',
            'issued_at' => now(),
        ]);
        Payment::query()->create([
            'receipt_number' => 'RCT-DASHBOARD-001',
            'student_id' => $student->id,
            'amount' => 100,
            'unallocated_amount' => 100,
            'currency' => 'USD',
            'method' => 'cash',
            'status' => 'completed',
            'received_at' => now(),
        ]);
        $financeOfficer = $this->userWithRole('Finance Officer');
        $financeOfficer->campuses()->attach($campus->id, ['is_primary' => true]);
        $this->assertTrue($financeOfficer->hasPermission('Payments.View'));
        $this->assertSame(
            1,
            Payment::query()
                ->whereHas('student', fn ($query) => $query->where('campus_id', $campus->id))
                ->whereHas('student.enrollments.intake', fn ($query) => $query->where('academic_session_id', $academicSession->id))
                ->count(),
        );

        $dashboard = $this->actingAs($financeOfficer, 'web')->getJson('/api/v1/admin/dashboard');
        $dashboard->assertOk()
            ->assertJsonPath('data.payments.received_total', 100)
            ->assertJsonPath('data.payments.outstanding_total', 100)
            ->assertJsonMissingPath('data.recent_admissions');
    }

    public function test_class_transfer_and_withdrawal_keep_separate_enrollment_history(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $campus = Campus::factory()->create();
        $room = Room::factory()->create(['campus_id' => $campus->id]);
        $category = CourseCategory::factory()->create();
        $course = Course::factory()->create(['category_id' => $category->id, 'status' => 'active', 'is_active' => true]);
        $intake = Intake::factory()->create(['campus_id' => $campus->id, 'course_id' => $course->id]);
        $sourceClass = $this->classForCourse($campus, $room, $course, $intake, 'TRANSFER-SOURCE');
        $targetClass = $this->classForCourse($campus, $room, $course, $intake, 'TRANSFER-TARGET');
        $student = $this->studentForCampus($campus);
        Enrollment::query()->create([
            'student_id' => $student->id,
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'status' => 'active',
        ]);
        $sourceEnrollment = ClassEnrollment::query()->create([
            'class_id' => $sourceClass->id,
            'student_id' => $student->id,
            'status' => 'enrolled',
        ]);

        $transfer = $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/class-enrollments/{$sourceEnrollment->id}/transfer", [
                'target_class_id' => $targetClass->id,
                'reason' => 'Schedule change requested.',
            ])
            ->assertOk();

        $this->assertDatabaseHas('class_enrollments', [
            'id' => $sourceEnrollment->id,
            'status' => 'transferred',
        ]);
        $this->assertDatabaseHas('class_enrollments', [
            'id' => $transfer->json('data.id'),
            'class_id' => $targetClass->id,
            'status' => 'enrolled',
        ]);
        $this->assertDatabaseHas('class_enrollment_history', [
            'class_enrollment_id' => $sourceEnrollment->id,
            'action' => 'transferred',
        ]);

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/class-enrollments/{$transfer->json('data.id')}/withdraw", [
                'reason' => 'personal',
                'effective_on' => now()->toDateString(),
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'withdrawn');
        $this->assertDatabaseHas('class_enrollment_history', [
            'class_enrollment_id' => $transfer->json('data.id'),
            'action' => 'withdrawn',
        ]);
    }

    #[Group('TC-CLS-008-P')]
    public function test_class_transfer_previews_positive_fee_difference_and_invoices_only_after_current_confirmation(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        $administrator->roles()->firstOrFail()->permissions()->syncWithoutDetaching(
            Permission::query()->where('name', 'Invoices.Create')->firstOrFail()->id,
        );
        SystemSetting::query()->updateOrCreate(
            ['key' => 'enrollment.generate_invoice'],
            ['group' => 'Enrollment', 'value' => true],
        );

        $campus = Campus::factory()->create();
        $room = Room::factory()->create(['campus_id' => $campus->id]);
        $category = CourseCategory::factory()->create();
        $sourceCourse = Course::factory()->create([
            'category_id' => $category->id,
            'status' => 'active',
            'is_active' => true,
        ]);
        $targetCourse = Course::factory()->create([
            'category_id' => $category->id,
            'status' => 'active',
            'is_active' => true,
        ]);
        $sourceIntake = Intake::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $sourceCourse->id,
        ]);
        $targetIntake = Intake::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $targetCourse->id,
        ]);
        $sourceClass = $this->classForCourse($campus, $room, $sourceCourse, $sourceIntake, 'FEE-TRANSFER-SOURCE');
        $targetClass = $this->classForCourse($campus, $room, $targetCourse, $targetIntake, 'FEE-TRANSFER-TARGET');
        $student = $this->studentForCampus($campus);
        foreach ([[$sourceCourse, $sourceIntake], [$targetCourse, $targetIntake]] as [$course, $intake]) {
            Enrollment::query()->create([
                'student_id' => $student->id,
                'course_id' => $course->id,
                'intake_id' => $intake->id,
                'status' => 'active',
            ]);
        }
        $sourceEnrollment = ClassEnrollment::query()->create([
            'class_id' => $sourceClass->id,
            'student_id' => $student->id,
            'status' => 'enrolled',
        ]);
        Invoice::query()->create([
            'invoice_number' => 'INV-FEE-TRANSFER-SOURCE',
            'student_id' => $student->id,
            'class_enrollment_id' => $sourceEnrollment->id,
            'class_id' => $sourceClass->id,
            'currency' => 'USD',
            'total_amount' => 100,
            'paid_amount' => 0,
            'status' => 'issued',
            'issued_at' => now(),
        ]);
        $this->createFeeVersion($targetCourse, $targetIntake, 150, 1, $administrator);
        $sourceSession = ScheduledSession::query()->create([
            'class_id' => $sourceClass->id,
            'room_id' => $room->id,
            'title' => 'Source class session',
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHour(),
            'status' => 'scheduled',
        ]);
        $targetSession = ScheduledSession::query()->create([
            'class_id' => $targetClass->id,
            'room_id' => $room->id,
            'title' => 'Target class session',
            'starts_at' => now()->addDays(3),
            'ends_at' => now()->addDays(3)->addHour(),
            'status' => 'scheduled',
        ]);

        $preview = $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/class-enrollments/{$sourceEnrollment->id}/transfer", [
                'target_class_id' => $targetClass->id,
                'reason' => 'Course change approved.',
            ])
            ->assertStatus(409)
            ->assertJsonPath('data.fee_difference', '50.00');

        $this->assertDatabaseCount('class_enrollments', 1);
        $this->assertDatabaseCount('invoices', 1);

        $invoicePermission = Permission::query()->where('name', 'Invoices.Create')->firstOrFail();
        $administrator->roles()->firstOrFail()->permissions()->detach($invoicePermission->id);
        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/class-enrollments/{$sourceEnrollment->id}/transfer", [
                'target_class_id' => $targetClass->id,
                'reason' => 'Course change approved.',
                'confirm_fee_difference' => true,
                'expected_fee_difference' => '50.00',
            ])
            ->assertForbidden();
        $this->assertDatabaseCount('class_enrollments', 1);
        $this->assertDatabaseCount('invoices', 1);
        $administrator->roles()->firstOrFail()->permissions()->attach($invoicePermission->id);

        $this->createFeeVersion($targetCourse, $targetIntake, 160, 2, $administrator);
        $staleConfirmation = $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/class-enrollments/{$sourceEnrollment->id}/transfer", [
                'target_class_id' => $targetClass->id,
                'reason' => 'Course change approved.',
                'confirm_fee_difference' => true,
                'expected_fee_difference' => $preview->json('data.fee_difference'),
            ])
            ->assertStatus(409)
            ->assertJsonPath('data.fee_difference', '60.00');
        $this->assertDatabaseCount('class_enrollments', 1);

        $transfer = $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/class-enrollments/{$sourceEnrollment->id}/transfer", [
                'target_class_id' => $targetClass->id,
                'reason' => 'Course change approved.',
                'confirm_fee_difference' => true,
                'expected_fee_difference' => $staleConfirmation->json('data.fee_difference'),
            ])
            ->assertOk()
            ->assertJsonPath('invoice.total_amount', '60.00')
            ->assertJsonPath('schedule.future_target_sessions', 1);

        $targetEnrollmentId = $transfer->json('data.id');
        $this->assertDatabaseHas('invoices', [
            'class_enrollment_id' => $targetEnrollmentId,
            'class_id' => $targetClass->id,
            'total_amount' => 60,
            'fee_version_id' => DB::table('course_fee_versions')
                ->where('course_id', $targetCourse->id)
                ->where('intake_id', $targetIntake->id)
                ->where('version', 2)
                ->value('id'),
        ]);
        $this->assertDatabaseHas('invoice_lines', [
            'invoice_id' => $transfer->json('invoice.id'),
            'description' => 'Class transfer fee difference',
            'amount' => 60,
        ]);
        $this->assertDatabaseHas('scheduled_sessions', [
            'id' => $sourceSession->id,
            'class_id' => $sourceClass->id,
        ]);
        $this->assertDatabaseHas('scheduled_sessions', [
            'id' => $targetSession->id,
            'class_id' => $targetClass->id,
        ]);
    }

    #[Group('TC-CLS-008-N')]
    public function test_class_transfer_blocks_negative_fee_difference_until_finance_review(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $administrator = $this->userWithRole('System Administrator');
        SystemSetting::query()->updateOrCreate(
            ['key' => 'enrollment.generate_invoice'],
            ['group' => 'Enrollment', 'value' => true],
        );

        $campus = Campus::factory()->create();
        $room = Room::factory()->create(['campus_id' => $campus->id]);
        $category = CourseCategory::factory()->create();
        $sourceCourse = Course::factory()->create([
            'category_id' => $category->id,
            'status' => 'active',
            'is_active' => true,
        ]);
        $targetCourse = Course::factory()->create([
            'category_id' => $category->id,
            'status' => 'active',
            'is_active' => true,
        ]);
        $sourceIntake = Intake::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $sourceCourse->id,
        ]);
        $targetIntake = Intake::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $targetCourse->id,
        ]);
        $sourceClass = $this->classForCourse($campus, $room, $sourceCourse, $sourceIntake, 'LOWER-FEE-SOURCE');
        $targetClass = $this->classForCourse($campus, $room, $targetCourse, $targetIntake, 'LOWER-FEE-TARGET');
        $student = $this->studentForCampus($campus);
        foreach ([[$sourceCourse, $sourceIntake], [$targetCourse, $targetIntake]] as [$course, $intake]) {
            Enrollment::query()->create([
                'student_id' => $student->id,
                'course_id' => $course->id,
                'intake_id' => $intake->id,
                'status' => 'active',
            ]);
        }
        $sourceEnrollment = ClassEnrollment::query()->create([
            'class_id' => $sourceClass->id,
            'student_id' => $student->id,
            'status' => 'enrolled',
        ]);
        Invoice::query()->create([
            'invoice_number' => 'INV-LOWER-FEE-SOURCE',
            'student_id' => $student->id,
            'class_enrollment_id' => $sourceEnrollment->id,
            'class_id' => $sourceClass->id,
            'currency' => 'USD',
            'total_amount' => 200,
            'paid_amount' => 0,
            'status' => 'issued',
            'issued_at' => now(),
        ]);
        $this->createFeeVersion($targetCourse, $targetIntake, 150, 1, $administrator);

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/class-enrollments/{$sourceEnrollment->id}/transfer", [
                'target_class_id' => $targetClass->id,
                'reason' => 'Lower-cost course requested.',
            ])
            ->assertStatus(409)
            ->assertJsonPath('data.fee_difference', '-50.00')
            ->assertJsonPath('data.manual_review_required', true);

        $this->assertDatabaseHas('class_enrollments', [
            'id' => $sourceEnrollment->id,
            'status' => 'enrolled',
        ]);
        $this->assertDatabaseCount('class_enrollments', 1);
        $this->assertDatabaseCount('invoices', 1);
    }

    #[Group('TC-ATT-001-N')]
    public function test_instructor_cannot_mark_attendance_for_an_unassigned_class(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $instructorUser = $this->userWithRole('Instructor');
        $instructorUser->campuses()->attach($campus->id, ['is_primary' => true]);
        $room = Room::factory()->create(['campus_id' => $campus->id]);
        $category = CourseCategory::factory()->create();
        $course = Course::factory()->create(['category_id' => $category->id, 'status' => 'active', 'is_active' => true]);
        $intake = Intake::factory()->create(['campus_id' => $campus->id, 'course_id' => $course->id]);
        $academicClass = $this->classForCourse($campus, $room, $course, $intake, 'UNASSIGNED-INSTRUCTOR');
        $instructor = Instructor::factory()->create(['user_id' => $instructorUser->id]);
        $student = $this->studentForCampus($campus);
        Enrollment::query()->create([
            'student_id' => $student->id,
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'status' => 'active',
        ]);
        ClassEnrollment::query()->create([
            'class_id' => $academicClass->id,
            'student_id' => $student->id,
            'status' => 'enrolled',
        ]);
        $session = ScheduledSession::query()->create([
            'class_id' => $academicClass->id,
            'room_id' => $room->id,
            'instructor_id' => $instructor->id,
            'title' => 'Unassigned class session',
            'starts_at' => now()->subHour(),
            'ends_at' => now(),
            'status' => 'scheduled',
        ]);

        $this->actingAs($instructorUser, 'web')
            ->postJson("/api/v1/admin/scheduled-sessions/{$session->id}/attendance", [
                'records' => [
                    ['student_id' => $student->id, 'status' => 'present'],
                ],
            ])
            ->assertForbidden();

        $academicClass->instructors()->attach($instructor->id, [
            'role' => 'lead',
            'effective_from' => now()->subDay()->toDateString(),
            'effective_to' => null,
        ]);
        $this->actingAs($instructorUser, 'web')
            ->postJson("/api/v1/admin/scheduled-sessions/{$session->id}/attendance", [
                'records' => [
                    ['student_id' => $student->id, 'status' => 'present'],
                ],
            ])
            ->assertOk();
    }

    #[Group('TC-STU-010-N')]
    public function test_attendance_cannot_be_marked_or_corrected_for_a_graduated_student(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $campus = Campus::factory()->create();
        $administrator = $this->userWithRole('Academy Administrator');
        $administrator->campuses()->attach($campus->id, ['is_primary' => true]);
        $room = Room::factory()->create(['campus_id' => $campus->id]);
        $category = CourseCategory::factory()->create();
        $course = Course::factory()->create([
            'category_id' => $category->id,
            'status' => 'active',
            'is_active' => true,
        ]);
        $intake = Intake::factory()->create([
            'campus_id' => $campus->id,
            'course_id' => $course->id,
        ]);
        $academicClass = $this->classForCourse($campus, $room, $course, $intake, 'GRADUATED-STUDENT');
        $student = $this->studentForCampus($campus);
        $student->update(['status' => Student::STATUS_GRADUATED]);
        ClassEnrollment::query()->create([
            'class_id' => $academicClass->id,
            'student_id' => $student->id,
            'status' => 'enrolled',
        ]);
        $session = ScheduledSession::query()->create([
            'class_id' => $academicClass->id,
            'room_id' => $room->id,
            'title' => 'Graduated student session',
            'starts_at' => now()->subHour(),
            'ends_at' => now(),
            'status' => 'scheduled',
        ]);
        $attendance = AttendanceRecord::query()->create([
            'scheduled_session_id' => $session->id,
            'student_id' => $student->id,
            'status' => 'present',
            'marked_by' => $administrator->id,
            'marked_at' => now()->subHour(),
            'locked_at' => now(),
        ]);

        $this->actingAs($administrator, 'web')
            ->postJson("/api/v1/admin/scheduled-sessions/{$session->id}/attendance", [
                'records' => [
                    ['student_id' => $student->id, 'status' => 'absent'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['records']);

        $this->actingAs($administrator, 'web')
            ->patchJson("/api/v1/admin/scheduled-sessions/{$session->id}/attendance/{$attendance->id}", [
                'status' => 'absent',
                'reason' => 'Correction requested',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->assertSame('present', $attendance->fresh()->status);
    }

    private function classForCourse(Campus $campus, Room $room, Course $course, Intake $intake, string $code): AcademicClass
    {
        return AcademicClass::query()->create([
            'campus_id' => $campus->id,
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'room_id' => $room->id,
            'code' => $code,
            'name' => $code,
            'delivery_mode' => 'onsite',
            'starts_on' => now()->subDay()->toDateString(),
            'ends_on' => now()->addMonth()->toDateString(),
            'capacity' => 10,
            'status' => 'active',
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

    private function createFeeVersion(Course $course, Intake $intake, int $amount, int $version, User $actor): void
    {
        $feeVersionId = DB::table('course_fee_versions')->insertGetId([
            'course_id' => $course->id,
            'intake_id' => $intake->id,
            'version' => $version,
            'currency' => 'USD',
            'total_amount' => $amount,
            'changed_by' => $actor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('course_fee_components')->insert([
            'fee_version_id' => $feeVersionId,
            'name' => 'Tuition',
            'amount' => $amount,
            'is_mandatory' => true,
            'created_at' => now(),
            'updated_at' => now(),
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
