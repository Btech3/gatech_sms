<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::table('courses', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->after('department_id')->constrained('course_categories')->restrictOnDelete();
            $table->string('status', 20)->default('active')->after('description');
            $table->string('delivery_mode', 20)->default('onsite')->after('status');
            $table->unsignedSmallInteger('default_capacity')->nullable()->after('delivery_mode');
            $table->string('duration_unit', 20)->default('months')->after('duration_months');
            $table->unsignedInteger('duration_value')->nullable()->after('duration_unit');
            $table->unsignedInteger('version')->default(1)->after('duration_value');
            $table->index(['status', 'category_id', 'name'], 'courses_status_category_name_index');
        });

        DB::table('courses')->whereNotNull('duration_months')->update([
            'duration_value' => DB::raw('duration_months'),
        ]);

        Schema::create('course_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('before_values')->nullable();
            $table->json('after_values');
            $table->timestamps();
            $table->unique(['course_id', 'version']);
        });

        Schema::create('course_prerequisites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->foreignId('prerequisite_course_id')->nullable()->constrained('courses')->cascadeOnDelete();
            $table->string('qualification', 180)->nullable();
            $table->string('severity', 20)->default('hard');
            $table->timestamps();
            $table->unique(['course_id', 'prerequisite_course_id']);
        });

        Schema::create('course_fee_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->foreignId('intake_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->char('currency', 3);
            $table->decimal('total_amount', 12, 2);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['course_id', 'intake_id', 'version'], 'course_fee_scope_version_unique');
        });

        Schema::create('course_fee_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fee_version_id')->constrained('course_fee_versions')->cascadeOnDelete();
            $table->string('name', 80);
            $table->decimal('amount', 12, 2);
            $table->boolean('is_mandatory')->default(true);
            $table->timestamps();
        });

        Schema::create('classes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campus_id')->constrained()->restrictOnDelete();
            $table->foreignId('course_id')->constrained()->restrictOnDelete();
            $table->foreignId('intake_id')->constrained()->restrictOnDelete();
            $table->foreignId('room_id')->nullable()->constrained()->nullOnDelete();
            $table->string('code', 60)->unique();
            $table->string('name', 180);
            $table->string('delivery_mode', 20);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->unsignedSmallInteger('capacity');
            $table->string('status', 20)->default('draft');
            $table->timestamps();
            $table->index(['campus_id', 'status', 'starts_on']);
        });

        Schema::create('class_instructors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_id')->constrained('classes')->cascadeOnDelete();
            $table->foreignId('instructor_id')->constrained()->restrictOnDelete();
            $table->string('role', 20)->default('lead');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->timestamps();
            $table->unique(['class_id', 'instructor_id', 'effective_from']);
        });

        Schema::create('class_enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_id')->constrained('classes')->restrictOnDelete();
            $table->foreignId('student_id')->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('enrolled');
            $table->text('reason')->nullable();
            $table->date('effective_on')->nullable();
            $table->foreignId('withdrawn_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['class_id', 'student_id']);
            $table->index(['student_id', 'status']);
        });

        Schema::create('class_enrollment_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_enrollment_id')->constrained()->cascadeOnDelete();
            $table->string('action', 30);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->text('reason')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('scheduled_sessions', function (Blueprint $table) {
            $table->foreignId('class_id')->nullable()->after('room_id')->constrained('classes')->cascadeOnDelete();
            $table->foreignId('instructor_id')->nullable()->after('class_id')->constrained()->nullOnDelete();
            $table->index(['class_id', 'starts_at', 'status']);
        });

        Schema::create('attendance_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scheduled_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20);
            $table->text('reason')->nullable();
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('marked_at')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();
            $table->unique(['scheduled_session_id', 'student_id']);
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number', 40)->unique();
            $table->foreignId('student_id')->constrained()->restrictOnDelete();
            $table->foreignId('class_enrollment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('class_id')->nullable()->constrained('classes')->nullOnDelete();
            $table->foreignId('fee_version_id')->nullable()->constrained('course_fee_versions')->nullOnDelete();
            $table->char('currency', 3)->default('USD');
            $table->decimal('total_amount', 12, 2);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->string('status', 20)->default('issued');
            $table->timestamp('issued_at');
            $table->timestamp('due_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['student_id', 'status', 'issued_at']);
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->string('description', 180);
            $table->decimal('amount', 12, 2);
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->string('receipt_number', 40)->unique();
            $table->foreignId('student_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->decimal('unallocated_amount', 12, 2)->default(0);
            $table->char('currency', 3)->default('USD');
            $table->string('method', 30);
            $table->string('reference', 120)->nullable();
            $table->string('status', 20)->default('completed');
            $table->timestamp('received_at');
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['student_id', 'received_at', 'status']);
        });

        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->timestamps();
            $table->unique(['payment_id', 'invoice_id']);
        });

        Schema::create('finance_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 30);
            $table->decimal('amount', 12, 2);
            $table->text('reason');
            $table->string('approval_status', 20)->default('pending');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_adjustments');
        Schema::dropIfExists('payment_allocations');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('attendance_records');
        Schema::table('scheduled_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('instructor_id');
            $table->dropConstrainedForeignId('class_id');
        });
        Schema::dropIfExists('class_enrollment_history');
        Schema::dropIfExists('class_enrollments');
        Schema::dropIfExists('class_instructors');
        Schema::dropIfExists('classes');
        Schema::dropIfExists('course_fee_components');
        Schema::dropIfExists('course_fee_versions');
        Schema::dropIfExists('course_prerequisites');
        Schema::dropIfExists('course_versions');
        Schema::table('courses', function (Blueprint $table) {
            $table->dropIndex('courses_status_category_name_index');
            $table->dropConstrainedForeignId('category_id');
            $table->dropColumn(['status', 'delivery_mode', 'default_capacity', 'duration_unit', 'duration_value', 'version']);
        });
        Schema::dropIfExists('course_categories');
    }
};
