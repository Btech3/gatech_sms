<?php

use App\Http\Controllers\Api\V1\Admin\AcademicClassController;
use App\Http\Controllers\Api\V1\Admin\AcademicHolidayController;
use App\Http\Controllers\Api\V1\Admin\AcademicSessionController;
use App\Http\Controllers\Api\V1\Admin\AcademyProfileController;
use App\Http\Controllers\Api\V1\Admin\AdmissionLetterController;
use App\Http\Controllers\Api\V1\Admin\ApplicationController;
use App\Http\Controllers\Api\V1\Admin\ApplicationDocumentController;
use App\Http\Controllers\Api\V1\Admin\AttendanceController;
use App\Http\Controllers\Api\V1\Admin\AuditLogController;
use App\Http\Controllers\Api\V1\Admin\CampusController;
use App\Http\Controllers\Api\V1\Admin\ClassEnrollmentController;
use App\Http\Controllers\Api\V1\Admin\CourseController;
use App\Http\Controllers\Api\V1\Admin\DashboardController;
use App\Http\Controllers\Api\V1\Admin\DepartmentController;
use App\Http\Controllers\Api\V1\Admin\FinanceController;
use App\Http\Controllers\Api\V1\Admin\InstructorController;
use App\Http\Controllers\Api\V1\Admin\IntakeController;
use App\Http\Controllers\Api\V1\Admin\PermissionController;
use App\Http\Controllers\Api\V1\Admin\RoleController;
use App\Http\Controllers\Api\V1\Admin\RoomController;
use App\Http\Controllers\Api\V1\Admin\ScheduleController;
use App\Http\Controllers\Api\V1\Admin\StudentActivityController;
use App\Http\Controllers\Api\V1\Admin\StudentController;
use App\Http\Controllers\Api\V1\Admin\StudentDocumentController;
use App\Http\Controllers\Api\V1\Admin\StudentExportController;
use App\Http\Controllers\Api\V1\Admin\StudentGroupController;
use App\Http\Controllers\Api\V1\Admin\StudentImportController;
use App\Http\Controllers\Api\V1\Admin\StudentProfileController;
use App\Http\Controllers\Api\V1\Admin\SystemSettingController;
use App\Http\Controllers\Api\V1\Admin\UserController;
use App\Http\Controllers\Api\V1\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Api\V1\Auth\AuthenticatedUserController;
use App\Http\Controllers\Api\V1\Auth\EmailChangeVerificationController;
use App\Http\Controllers\Api\V1\Auth\EmailVerificationController;
use App\Http\Controllers\Api\V1\Auth\InvitationController;
use App\Http\Controllers\Api\V1\Auth\MfaController;
use App\Http\Controllers\Api\V1\Auth\PasswordRecoveryController;
use App\Http\Controllers\Api\V1\Auth\ProfileController;
use App\Http\Controllers\Api\V1\Auth\PublicApplicationController;
use App\Http\Controllers\Api\V1\Auth\RegistrationController;
use App\Http\Controllers\Api\V1\Auth\ResendVerificationController;
use App\Http\Middleware\EnforceIdleSession;
use App\Http\Middleware\EnsureAdmissionsPublicEnabled;
use App\Http\Middleware\EnsureMfaVerified;
use App\Http\Middleware\RequireHttps;
use Illuminate\Support\Facades\Route;

Route::get('/v1/auth/email/verify/{id}/{hash}', EmailVerificationController::class)
    ->middleware([RequireHttps::class, 'signed', 'throttle:6,1'])
    ->name('verification.verify');

Route::get('/v1/auth/email/change/verify/{id}/{hash}', EmailChangeVerificationController::class)
    ->middleware([RequireHttps::class, 'signed', 'throttle:6,1'])
    ->name('api.v1.auth.email-change.verify');

Route::prefix('v1/auth')
    ->middleware(RequireHttps::class)
    ->name('api.v1.auth.')
    ->group(function () {
        Route::get('/admissions/config', [PublicApplicationController::class, 'config'])
            ->middleware(['throttle:30,1,public-admissions-config', EnsureAdmissionsPublicEnabled::class])
            ->name('admissions.public.config');
        Route::post('/admissions/applications', [PublicApplicationController::class, 'store'])
            ->middleware(['throttle:10,1,public-admissions-submit', EnsureAdmissionsPublicEnabled::class])
            ->name('admissions.public.store');
        Route::get('/admissions/applications/{application:application_number}/verify-email', [PublicApplicationController::class, 'showEmailVerification'])
            ->middleware(['web', 'throttle:6,1,public-admissions-verify'])
            ->name('admissions.public.verify-email.show');
        Route::post('/admissions/applications/{application:application_number}/verify-email', [PublicApplicationController::class, 'verifyEmail'])
            ->middleware(['web', 'throttle:6,1,public-admissions-verify'])
            ->name('admissions.public.verify-email');
        Route::post('/admissions/applications/status', [PublicApplicationController::class, 'status'])
            ->middleware('throttle:10,1,public-admissions-status')
            ->name('admissions.public.status');

        Route::get('/invitations/{user}/{token}', [InvitationController::class, 'show'])
            ->whereNumber('user')
            ->middleware('throttle:10,1')
            ->name('invitation.show');
        Route::post('/invitations/accept', [InvitationController::class, 'accept'])
            ->middleware('throttle:6,1')
            ->name('invitation.accept');

        // Registration grants no role; authorization remains deferred to approved RBAC.
        Route::post('/register', [RegistrationController::class, 'store'])
            ->middleware('throttle:5,1')
            ->name('register');

        Route::post('/email/verification-notification', [ResendVerificationController::class, 'store'])
            ->middleware('throttle:6,1')
            ->name('verification.send');

        Route::post('/password/forgot', [PasswordRecoveryController::class, 'requestLink'])
            ->middleware('throttle:6,1')
            ->name('password.forgot');

        Route::post('/password/reset', [PasswordRecoveryController::class, 'reset'])
            ->middleware('throttle:6,1')
            ->name('password.reset');

        Route::post('/login', [AuthenticatedSessionController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('login');

        Route::post('/mfa/enrollment/start', [MfaController::class, 'startEnrollment'])
            ->middleware('throttle:10,1')
            ->name('mfa.enrollment.start');
        Route::post('/mfa/enrollment/confirm', [MfaController::class, 'confirmEnrollment'])
            ->middleware('throttle:10,1')
            ->name('mfa.enrollment.confirm');
        Route::post('/mfa/verify', [MfaController::class, 'verify'])
            ->middleware('throttle:10,1')
            ->name('mfa.verify');
        Route::post('/mfa/recovery', [MfaController::class, 'verifyRecoveryCode'])
            ->middleware('throttle:10,1')
            ->name('mfa.recovery');

        Route::middleware(['auth:sanctum', EnforceIdleSession::class, EnsureMfaVerified::class])->group(function () {
            Route::get('/user', AuthenticatedUserController::class)->name('user');
            Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
            Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
            Route::get('/profile/photo', [ProfileController::class, 'showPhoto'])->name('profile.photo');
            Route::put('/password', [ProfileController::class, 'changePassword'])->name('password.change');
        });
    });

Route::prefix('v1/admin')
    ->middleware([RequireHttps::class, 'auth:sanctum', EnforceIdleSession::class, EnsureMfaVerified::class])
    ->name('api.v1.admin.')
    ->group(function () {
        Route::get('/applications', [ApplicationController::class, 'index'])
            ->middleware('permission:Admissions.View')
            ->name('applications.index');
        Route::post('/applications', [ApplicationController::class, 'store'])
            ->middleware('permission:Admissions.Create')
            ->name('applications.store');
        Route::get('/applications/{application}', [ApplicationController::class, 'show'])
            ->whereNumber('application')
            ->middleware('permission:Admissions.View')
            ->name('applications.show');
        Route::post('/applications/{application}/review', [ApplicationController::class, 'review'])
            ->whereNumber('application')
            ->middleware('permission:Admissions.Review')
            ->name('applications.review');
        Route::post('/applications/{application}/decision', [ApplicationController::class, 'decide'])
            ->whereNumber('application')
            ->middleware('permission:Admissions.Decide')
            ->name('applications.decide');
        Route::post('/applications/{application}/admit', [ApplicationController::class, 'admit'])
            ->whereNumber('application')
            ->middleware('permission:Admissions.Admit')
            ->name('applications.admit');
        Route::get('/applications/{application}/letter', [AdmissionLetterController::class, 'download'])
            ->whereNumber('application')
            ->middleware('permission:Admissions.View')
            ->name('applications.letter');
        Route::post('/applications/{application}/withdraw', [ApplicationController::class, 'withdraw'])
            ->whereNumber('application')
            ->middleware('permission:Admissions.Manage')
            ->name('applications.withdraw');
        Route::post('/applications/{application}/waitlist/promote', [ApplicationController::class, 'waitlistPromote'])
            ->whereNumber('application')
            ->middleware('permission:Admissions.Decide')
            ->name('applications.waitlist.promote');
        Route::get('/applications/{application}/documents', [ApplicationDocumentController::class, 'index'])
            ->whereNumber('application')
            ->middleware('permission:Admissions.View')
            ->name('applications.documents.index');
        Route::post('/applications/{application}/documents', [ApplicationDocumentController::class, 'store'])
            ->whereNumber('application')
            ->middleware('permission:Admissions.Manage')
            ->name('applications.documents.store');
        Route::get('/applications/{application}/documents/{document}', [ApplicationDocumentController::class, 'show'])
            ->whereNumber('application')
            ->whereNumber('document')
            ->middleware('permission:Admissions.View')
            ->name('applications.documents.show');
        Route::post('/applications/{application}/documents/{document}/verify', [ApplicationDocumentController::class, 'verify'])
            ->whereNumber('application')
            ->whereNumber('document')
            ->middleware('permission:Admissions.Review')
            ->name('applications.documents.verify');
        Route::delete('/applications/{application}/documents/{document}', [ApplicationDocumentController::class, 'destroy'])
            ->whereNumber('application')
            ->whereNumber('document')
            ->middleware('permission:Admissions.Manage')
            ->name('applications.documents.destroy');

        Route::get('/users', [UserController::class, 'index'])
            ->middleware('permission:Users.Manage')
            ->name('users.index');
        Route::post('/users', [UserController::class, 'store'])
            ->middleware('permission:Users.Manage')
            ->name('users.store');
        Route::post('/instructors', [InstructorController::class, 'store'])
            ->middleware('permission:Instructors.Create')
            ->name('instructors.store');
        Route::get('/students', [StudentController::class, 'index'])
            ->middleware('permission:Students.View')
            ->name('students.index');
        Route::post('/students', [StudentController::class, 'store'])
            ->middleware('permission:Students.Create')
            ->name('students.store');
        Route::get('/students/{student}', [StudentController::class, 'show'])
            ->whereNumber('student')
            ->middleware('permission:Students.View')
            ->name('students.show');
        Route::patch('/students/{student}', [StudentController::class, 'update'])
            ->whereNumber('student')
            ->middleware('permission:Students.Edit')
            ->name('students.update');
        Route::patch('/students/{student}/status', [StudentController::class, 'changeStatus'])
            ->whereNumber('student')
            ->middleware('permission:Students.ChangeStatus')
            ->name('students.status');
        Route::post('/students/{student}/reactivation', [StudentController::class, 'reactivateWithdrawn'])
            ->whereNumber('student')
            ->middleware('permission:Students.ApproveWithdrawnReactivation')
            ->name('students.reactivate');
        Route::get('/students/imports/template', [StudentImportController::class, 'template'])
            ->middleware('permission:Students.Import')
            ->name('students.imports.template');
        Route::post('/students/imports/preview', [StudentImportController::class, 'preview'])
            ->middleware('permission:Students.Import')
            ->name('students.imports.preview');
        Route::post('/students/imports/{import}/confirm', [StudentImportController::class, 'confirm'])
            ->whereNumber('import')
            ->middleware('permission:Students.Import')
            ->name('students.imports.confirm');
        Route::get('/students/imports/{import}/report', [StudentImportController::class, 'report'])
            ->whereNumber('import')
            ->middleware('permission:Students.Import')
            ->name('students.imports.report');
        Route::get('/students/{student}/admissions', [StudentProfileController::class, 'admissions'])
            ->whereNumber('student')
            ->middleware('permission:Admissions.View')
            ->name('students.admissions');
        Route::get('/students/{student}/enrollments', [StudentProfileController::class, 'enrollments'])
            ->whereNumber('student')
            ->middleware('permission:Students.View')
            ->name('students.enrollments');
        Route::get('/students/{student}/attendance', [StudentProfileController::class, 'attendance'])
            ->whereNumber('student')
            ->middleware('permission:Students.View')
            ->name('students.attendance');
        Route::get('/students/{student}/payments', [StudentProfileController::class, 'payments'])
            ->whereNumber('student')
            ->middleware('permission:Payments.View')
            ->name('students.payments');
        Route::get('/students/{student}/activity', [StudentActivityController::class, 'index'])
            ->whereNumber('student')
            ->middleware('permission:Audit.View')
            ->name('students.activity');
        Route::get('/students/{student}/documents', [StudentDocumentController::class, 'index'])
            ->whereNumber('student')
            ->middleware('permission:Documents.Manage')
            ->name('students.documents.index');
        Route::post('/students/{student}/documents', [StudentDocumentController::class, 'store'])
            ->whereNumber('student')
            ->middleware('permission:Documents.Manage')
            ->name('students.documents.store');
        Route::get('/students/{student}/documents/{document}', [StudentDocumentController::class, 'show'])
            ->whereNumber('student')
            ->whereNumber('document')
            ->middleware('permission:Documents.Manage')
            ->name('students.documents.show');
        Route::post('/students/{student}/documents/{document}/verify', [StudentDocumentController::class, 'verify'])
            ->whereNumber('student')
            ->whereNumber('document')
            ->middleware('permission:Documents.Manage')
            ->name('students.documents.verify');
        Route::delete('/students/{student}/documents/{document}', [StudentDocumentController::class, 'destroy'])
            ->whereNumber('student')
            ->whereNumber('document')
            ->middleware('permission:Documents.Manage')
            ->name('students.documents.destroy');
        Route::get('/student-groups', [StudentGroupController::class, 'index'])
            ->middleware('permission:Students.View')
            ->name('student-groups.index');
        Route::post('/student-groups', [StudentGroupController::class, 'store'])
            ->middleware('permission:Students.Manage')
            ->name('student-groups.store');
        Route::get('/student-groups/{group}', [StudentGroupController::class, 'show'])
            ->whereNumber('group')
            ->middleware('permission:Students.View')
            ->name('student-groups.show');
        Route::post('/student-groups/{group}/members', [StudentGroupController::class, 'addMembers'])
            ->whereNumber('group')
            ->middleware('permission:Students.Manage')
            ->name('student-groups.members.add');
        Route::delete('/student-groups/{group}/members', [StudentGroupController::class, 'removeMembers'])
            ->whereNumber('group')
            ->middleware('permission:Students.Manage')
            ->name('student-groups.members.remove');
        Route::post('/student-groups/{group}/archive', [StudentGroupController::class, 'archive'])
            ->whereNumber('group')
            ->middleware('permission:Students.Manage')
            ->name('student-groups.archive');
        Route::post('/students/export', [StudentExportController::class, 'store'])
            ->middleware('permission:Students.Export')
            ->name('students.export');
        Route::get('/student-exports/{studentExport}', [StudentExportController::class, 'show'])
            ->whereNumber('studentExport')
            ->middleware('permission:Students.Export')
            ->name('student-exports.show');
        Route::get('/student-exports/{studentExport}/download', [StudentExportController::class, 'download'])
            ->whereNumber('studentExport')
            ->middleware('permission:Students.Export')
            ->name('student-exports.download');
        Route::get('/course-categories', [CourseController::class, 'categoryIndex'])
            ->middleware('permission:Courses.Manage')
            ->name('course-categories.index');
        Route::post('/course-categories', [CourseController::class, 'categoryStore'])
            ->middleware('permission:Courses.Manage')
            ->name('course-categories.store');
        Route::patch('/course-categories/{category}', [CourseController::class, 'categoryUpdate'])
            ->middleware('permission:Courses.Manage')
            ->name('course-categories.update');
        Route::delete('/course-categories/{category}', [CourseController::class, 'categoryDestroy'])
            ->middleware('permission:Courses.Manage')
            ->name('course-categories.destroy');
        Route::get('/courses', [CourseController::class, 'index'])
            ->middleware('permission:Courses.View')
            ->name('courses.index');
        Route::post('/courses', [CourseController::class, 'store'])
            ->middleware('permission:Courses.Create')
            ->name('courses.store');
        Route::get('/courses/{course}', [CourseController::class, 'show'])
            ->middleware('permission:Courses.View')
            ->name('courses.show');
        Route::patch('/courses/{course}', [CourseController::class, 'update'])
            ->middleware('permission:Courses.Edit')
            ->name('courses.update');
        Route::post('/courses/{course}/publish', [CourseController::class, 'publish'])
            ->middleware('permission:Courses.Edit')
            ->name('courses.publish');
        Route::post('/courses/{course}/archive', [CourseController::class, 'archive'])
            ->middleware('permission:Courses.Archive')
            ->name('courses.archive');
        Route::put('/courses/{course}/fees', [CourseController::class, 'fees'])
            ->middleware('permission:Courses.ManageFees')
            ->name('courses.fees');
        Route::put('/courses/{course}/prerequisites', [CourseController::class, 'prerequisites'])
            ->middleware('permission:Courses.Edit')
            ->name('courses.prerequisites');
        Route::post('/courses/{course}/restore', [CourseController::class, 'restore'])
            ->middleware('permission:Courses.Edit')
            ->name('courses.restore');

        Route::get('/classes', [AcademicClassController::class, 'index'])
            ->middleware('permission:Classes.View')
            ->name('classes.index');
        Route::post('/classes', [AcademicClassController::class, 'store'])
            ->middleware('permission:Classes.Create')
            ->name('classes.store');
        Route::get('/classes/{academicClass}', [AcademicClassController::class, 'show'])
            ->middleware('permission:Classes.View')
            ->name('classes.show');
        Route::patch('/classes/{academicClass}/capacity', [AcademicClassController::class, 'capacity'])
            ->middleware('permission:Classes.Edit')
            ->name('classes.capacity');
        Route::post('/classes/{academicClass}/publish', [AcademicClassController::class, 'publish'])
            ->middleware('permission:Classes.Edit')
            ->name('classes.publish');
        Route::post('/classes/{academicClass}/close', [AcademicClassController::class, 'close'])
            ->middleware('permission:Classes.Edit')
            ->name('classes.close');
        Route::post('/classes/{academicClass}/instructors', [AcademicClassController::class, 'assignInstructor'])
            ->middleware('permission:Classes.Edit')
            ->name('classes.instructors.assign');
        Route::get('/classes/{academicClass}/roster', [AcademicClassController::class, 'roster'])
            ->middleware('permission:Classes.View')
            ->name('classes.roster');

        Route::post('/class-enrollments', [ClassEnrollmentController::class, 'store'])
            ->middleware('permission:Enrollment.Create')
            ->name('class-enrollments.store');
        Route::post('/class-enrollments/{enrollment}/transfer', [ClassEnrollmentController::class, 'transfer'])
            ->middleware('permission:Enrollment.Transfer')
            ->name('class-enrollments.transfer');
        Route::post('/class-enrollments/{enrollment}/withdraw', [ClassEnrollmentController::class, 'withdraw'])
            ->middleware('permission:Enrollment.Withdraw')
            ->name('class-enrollments.withdraw');
        Route::post('/class-enrollments/bulk', [ClassEnrollmentController::class, 'bulk'])
            ->middleware('permission:Enrollment.Create')
            ->name('class-enrollments.bulk');

        Route::get('/scheduled-sessions', [ScheduleController::class, 'index'])
            ->middleware('permission:Schedule.View')
            ->name('scheduled-sessions.index');
        Route::post('/scheduled-sessions', [ScheduleController::class, 'store'])
            ->middleware('permission:Schedule.Create')
            ->name('scheduled-sessions.store');
        Route::post('/scheduled-sessions/{session}/cancel', [ScheduleController::class, 'cancel'])
            ->middleware('permission:Schedule.Cancel')
            ->name('scheduled-sessions.cancel');
        Route::post('/scheduled-sessions/{session}/complete', [ScheduleController::class, 'complete'])
            ->middleware('permission:Schedule.Edit')
            ->name('scheduled-sessions.complete');

        Route::post('/scheduled-sessions/{session}/attendance', [AttendanceController::class, 'store'])
            ->middleware('permission:Attendance.Mark')
            ->name('attendance.store');
        Route::patch('/scheduled-sessions/{session}/attendance/{record}', [AttendanceController::class, 'update'])
            ->middleware('permission:Attendance.Correct')
            ->name('attendance.update');
        Route::get('/attendance/export', [AttendanceController::class, 'export'])
            ->middleware('permission:Attendance.Export')
            ->name('attendance.export');

        Route::get('/invoices', [FinanceController::class, 'invoiceIndex'])
            ->middleware('permission:Payments.View')
            ->name('invoices.index');
        Route::post('/payments', [FinanceController::class, 'recordPayment'])
            ->middleware('permission:Payments.Record')
            ->name('payments.store');
        Route::get('/payments', [FinanceController::class, 'paymentIndex'])
            ->middleware('permission:Payments.View')
            ->name('payments.index');

        Route::get('/dashboard', [DashboardController::class, 'show'])
            ->middleware('permission:Dashboard.View')
            ->name('dashboard.show');
        Route::post('/users/{user}/invitation', [UserController::class, 'resendInvitation'])
            ->whereNumber('user')
            ->middleware('permission:Users.Manage')
            ->name('users.invitation.resend');
        Route::post('/users/{user}/password-reset', [UserController::class, 'sendPasswordReset'])
            ->whereNumber('user')
            ->middleware('permission:Users.Manage')
            ->name('users.password-reset');
        Route::patch('/users/{user}/deactivate', [UserController::class, 'deactivate'])
            ->whereNumber('user')
            ->middleware('permission:Users.Manage')
            ->name('users.deactivate');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])
            ->whereNumber('user')
            ->middleware('permission:Users.Manage')
            ->name('users.destroy');

        Route::get('/audit-logs', [AuditLogController::class, 'index'])
            ->middleware('permission:Audit.View')
            ->name('audit-logs.index');
        Route::get('/audit-logs/export', [AuditLogController::class, 'export'])
            ->middleware('permission:Audit.Export')
            ->name('audit-logs.export');
        Route::put('/audit-logs/{auditLog}', [AuditLogController::class, 'denyMutation'])
            ->whereNumber('auditLog')
            ->middleware('permission:Audit.View')
            ->name('audit-logs.update');
        Route::patch('/audit-logs/{auditLog}', [AuditLogController::class, 'denyMutation'])
            ->whereNumber('auditLog')
            ->middleware('permission:Audit.View')
            ->name('audit-logs.patch');
        Route::delete('/audit-logs/{auditLog}', [AuditLogController::class, 'denyMutation'])
            ->whereNumber('auditLog')
            ->middleware('permission:Audit.View')
            ->name('audit-logs.destroy');

        Route::get('/settings', [SystemSettingController::class, 'index'])
            ->middleware('permission:Settings.Manage')
            ->name('settings.index');
        Route::get('/settings/{key}', [SystemSettingController::class, 'show'])
            ->middleware('permission:Settings.Manage')
            ->name('settings.show');
        Route::put('/settings/{key}', [SystemSettingController::class, 'update'])
            ->middleware('permission:Settings.Manage')
            ->name('settings.update');

        Route::get('/academic-holidays', [AcademicHolidayController::class, 'index'])
            ->middleware('permission:Settings.Manage')
            ->name('academic-holidays.index');
        Route::post('/academic-holidays', [AcademicHolidayController::class, 'store'])
            ->middleware('permission:Settings.Manage')
            ->name('academic-holidays.store');

        Route::get('/academic-sessions', [AcademicSessionController::class, 'index'])
            ->middleware('permission:Settings.Manage')
            ->name('academic-sessions.index');
        Route::post('/academic-sessions', [AcademicSessionController::class, 'store'])
            ->middleware('permission:Settings.Manage')
            ->name('academic-sessions.store');
        Route::patch('/academic-sessions/{academic_session}', [AcademicSessionController::class, 'update'])
            ->whereNumber('academic_session')
            ->middleware('permission:Settings.Manage')
            ->name('academic-sessions.update');

        Route::get('/intakes', [IntakeController::class, 'index'])
            ->middleware('permission:Settings.Manage')
            ->name('intakes.index');
        Route::post('/intakes', [IntakeController::class, 'store'])
            ->middleware('permission:Settings.Manage')
            ->name('intakes.store');
        Route::patch('/intakes/{intake}', [IntakeController::class, 'update'])
            ->whereNumber('intake')
            ->middleware('permission:Settings.Manage')
            ->name('intakes.update');

        Route::get('/departments', [DepartmentController::class, 'index'])
            ->middleware('permission:Settings.Manage')
            ->name('departments.index');
        Route::post('/departments', [DepartmentController::class, 'store'])
            ->middleware('permission:Settings.Manage')
            ->name('departments.store');
        Route::patch('/departments/{department}', [DepartmentController::class, 'update'])
            ->whereNumber('department')
            ->middleware('permission:Settings.Manage')
            ->name('departments.update');
        Route::delete('/departments/{department}', [DepartmentController::class, 'destroy'])
            ->whereNumber('department')
            ->middleware('permission:Settings.Manage')
            ->name('departments.destroy');

        Route::get('/academy-profile', [AcademyProfileController::class, 'show'])
            ->middleware('permission:Settings.Manage')
            ->name('academy-profile.show');
        Route::put('/academy-profile', [AcademyProfileController::class, 'update'])
            ->middleware('permission:Settings.Manage')
            ->name('academy-profile.update');

        Route::get('/roles', [RoleController::class, 'index'])
            ->middleware('permission:Roles.Manage')
            ->name('roles.index');
        Route::post('/roles', [RoleController::class, 'store'])
            ->middleware('permission:Roles.Manage')
            ->name('roles.store');
        Route::get('/roles/{role}', [RoleController::class, 'show'])
            ->whereNumber('role')
            ->middleware('permission:Roles.Manage')
            ->name('roles.show');
        Route::patch('/roles/{role}', [RoleController::class, 'update'])
            ->whereNumber('role')
            ->middleware('permission:Roles.Manage')
            ->name('roles.update');
        Route::delete('/roles/{role}', [RoleController::class, 'destroy'])
            ->whereNumber('role')
            ->middleware('permission:Roles.Manage')
            ->name('roles.destroy');
        Route::post('/roles/{role}/clone', [RoleController::class, 'cloneRole'])
            ->whereNumber('role')
            ->middleware('permission:Roles.Manage')
            ->name('roles.clone');

        Route::get('/permissions', [PermissionController::class, 'index'])
            ->middleware('permission:Permissions.Manage')
            ->name('permissions.index');
        Route::get('/roles/{role}/permissions', [PermissionController::class, 'showMatrix'])
            ->whereNumber('role')
            ->middleware('permission:Permissions.Manage')
            ->name('roles.permissions.show');
        Route::put('/roles/{role}/permissions', [PermissionController::class, 'updateMatrix'])
            ->whereNumber('role')
            ->middleware('permission:Permissions.Manage')
            ->name('roles.permissions.update');

        Route::get('/campuses', [CampusController::class, 'index'])
            ->middleware('permission:Settings.Manage')
            ->name('campuses.index');
        Route::post('/campuses', [CampusController::class, 'store'])
            ->middleware('permission:Settings.Manage')
            ->name('campuses.store');
        Route::get('/campuses/{campus}', [CampusController::class, 'show'])
            ->whereNumber('campus')
            ->middleware('permission:Settings.Manage')
            ->name('campuses.show');
        Route::patch('/campuses/{campus}', [CampusController::class, 'update'])
            ->whereNumber('campus')
            ->middleware('permission:Settings.Manage')
            ->name('campuses.update');

        Route::get('/campuses/{campus}/rooms', [RoomController::class, 'index'])
            ->whereNumber('campus')
            ->scopeBindings()
            ->middleware('permission:Settings.Manage')
            ->name('campuses.rooms.index');
        Route::post('/campuses/{campus}/rooms', [RoomController::class, 'store'])
            ->whereNumber('campus')
            ->scopeBindings()
            ->middleware('permission:Settings.Manage')
            ->name('campuses.rooms.store');
        Route::patch('/campuses/{campus}/rooms/{room}', [RoomController::class, 'update'])
            ->whereNumber('campus')
            ->whereNumber('room')
            ->scopeBindings()
            ->middleware('permission:Settings.Manage')
            ->name('campuses.rooms.update');
    });
