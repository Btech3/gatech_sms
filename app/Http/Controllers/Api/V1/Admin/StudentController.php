<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\CreateStudentRequest;
use App\Http\Requests\Api\V1\Admin\UpdateStudentRequest;
use App\Http\Resources\Api\V1\Admin\StudentResource;
use App\Models\Applicant;
use App\Models\ClassEnrollmentHistory;
use App\Models\Student;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\CampusAccess;
use App\Services\Finance\InvoiceBalance;
use App\Services\Students\StudentDirectory;
use App\Services\Students\StudentNumberGenerator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class StudentController extends Controller
{
    public function index(
        Request $request,
        CampusAccess $campusAccess,
        InvoiceBalance $invoiceBalance,
        StudentDirectory $directory,
    ): AnonymousResourceCollection {
        $filters = $request->validate([
            'status' => ['sometimes', 'string', 'in:all,active,inactive,withdrawn,graduated'],
            'course_id' => ['sometimes', 'integer'],
            'class_id' => ['sometimes', 'integer'],
            'cohort_id' => ['sometimes', 'integer', 'exists:student_groups,id'],
            'search' => ['sometimes', 'string', 'min:2', 'max:100'],
            'sort_by' => ['sometimes', 'string', 'in:student_number,status,created_at'],
            'sort_direction' => ['sometimes', 'string', 'in:asc,desc'],
            'per_page' => ['sometimes', 'integer', 'in:25,50,100'],
        ]);
        $actor = $this->actor($request);
        $query = $directory->queryFor($actor, $campusAccess, $filters);

        $query->orderBy(
            $filters['sort_by'] ?? 'created_at',
            $filters['sort_direction'] ?? 'desc',
        )->orderBy('id');

        $countFilters = ['status' => 'all'];
        $countQuery = $directory->queryFor($actor, $campusAccess, $countFilters);
        $statusCounts = $countQuery
            ->selectRaw('status, COUNT(*) AS aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $statusCounts = collect(Student::STATUSES)
            ->mapWithKeys(fn (string $status): array => [$status => (int) ($statusCounts[$status] ?? 0)])
            ->prepend((int) $statusCounts->sum(), 'all');

        $students = $query->paginate($filters['per_page'] ?? 25);
        if ($actor->hasPermission('Payments.View')) {
            $balances = $invoiceBalance->amountsByStudent($students->getCollection()->modelKeys());
            $students->getCollection()->each(function (Student $student) use ($balances): void {
                $student->setAttribute('outstanding_balance_by_currency', $balances->get($student->id, []));
                $student->setAttribute('has_outstanding_balance', $balances->has($student->id));
            });
        }

        return StudentResource::collection($students)->additional(['status_counts' => $statusCounts]);
    }

    public function store(
        CreateStudentRequest $request,
        CampusAccess $campusAccess,
        StudentNumberGenerator $studentNumbers,
        AuditLogger $auditLogger,
    ): JsonResponse {
        $actor = $this->actor($request);
        $attributes = $request->validated();
        $campusAccess->findFor($actor, (int) $attributes['campus_id']);

        $duplicate = $this->findDuplicate($attributes);

        if ($duplicate !== null) {
            $canViewDuplicate = $actor->hasPermission('Students.View')
                && $this->studentQuery($actor, $campusAccess)->whereKey($duplicate->id)->exists();

            return response()->json([
                'message' => 'A possible duplicate student already exists.',
                'duplicate_student' => $canViewDuplicate ? [
                    'id' => $duplicate->id,
                    'student_number' => $duplicate->student_number,
                    'url' => route('api.v1.admin.students.show', $duplicate),
                ] : null,
            ], Response::HTTP_CONFLICT);
        }

        $student = DB::transaction(function () use ($attributes, $actor, $request, $studentNumbers, $auditLogger): Student {
            $applicant = Applicant::query()->create(Arr::only($attributes, [
                'first_name',
                'last_name',
                'email',
                'phone',
                'date_of_birth',
                'gender',
                'guardian_name',
                'guardian_phone',
                'campus_id',
            ]));

            $student = Student::query()->create([
                'student_number' => $studentNumbers->next(),
                'applicant_id' => $applicant->id,
                'campus_id' => $attributes['campus_id'],
                'status' => Student::STATUS_ACTIVE,
            ]);

            $auditLogger->record(
                $actor,
                'Students',
                'created',
                'student',
                $student->id,
                afterValues: [
                    'student_number' => $student->student_number,
                    'campus_id' => $student->campus_id,
                    'status' => $student->status,
                ],
                request: $request,
            );

            return $student;
        });

        return StudentResource::make($student->load('applicant'))
            ->additional([
                'message' => 'The student was created.',
                'profile_url' => route('api.v1.admin.students.show', $student),
            ])
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(
        Request $request,
        Student $student,
        CampusAccess $campusAccess,
        InvoiceBalance $invoiceBalance,
    ): StudentResource {
        $actor = $this->actor($request);
        $student = $this->studentQuery($actor, $campusAccess)
            ->with([
                'applicant',
                'enrollments.course:id,name',
                'classEnrollments.academicClass:id,code',
                'groups' => fn (BelongsToMany $groups) => $groups
                    ->wherePivotNull('left_at')
                    ->whereNull('student_groups.archived_at'),
            ])
            ->whereKey($student->id)
            ->firstOrFail();

        if ($actor->hasPermission('Payments.View')) {
            $balances = $invoiceBalance->amountsByCurrency(
                $invoiceBalance->outstandingInvoices()->where('student_id', $student->id),
            );
            $student->setAttribute('outstanding_balance_by_currency', $balances->all());
            $student->setAttribute('has_outstanding_balance', $balances->isNotEmpty());
        }

        return new StudentResource($student);
    }

    public function update(
        UpdateStudentRequest $request,
        Student $student,
        CampusAccess $campusAccess,
        AuditLogger $auditLogger,
    ): StudentResource {
        $actor = $this->actor($request);
        $attributes = $request->validated();
        $expectedUpdatedAt = isset($attributes['expected_updated_at'])
            ? Carbon::parse($attributes['expected_updated_at'])
            : null;
        unset($attributes['expected_updated_at']);

        $student = DB::transaction(function () use ($student, $actor, $campusAccess, $auditLogger, $attributes, $expectedUpdatedAt, $request): Student {
            $student = $this->studentQuery($actor, $campusAccess)
                ->with('applicant')
                ->whereKey($student->id)
                ->lockForUpdate()
                ->firstOrFail();
            if ($expectedUpdatedAt === null) {
                throw ValidationException::withMessages([
                    'expected_updated_at' => ['Reload the student profile before saving changes.'],
                ]);
            }
            if (! $student->updated_at?->equalTo($expectedUpdatedAt)) {
                abort(409, 'This student was updated by another user. Reload the profile and try again.');
            }
            $applicant = $student->applicant;
            $before = [];

            foreach (array_keys($attributes) as $attribute) {
                $before[$attribute] = $applicant->getRawOriginal($attribute);
            }

            $applicant->fill($attributes);
            $changes = $applicant->getDirty();

            if ($changes !== []) {
                $applicant->save();
                $student->touch();
                $auditLogger->record(
                    $actor,
                    'Students',
                    'updated',
                    'student',
                    $student->id,
                    beforeValues: Arr::only($before, array_keys($changes)),
                    afterValues: Arr::only($applicant->getAttributes(), array_keys($changes)),
                    request: $request,
                );
            }

            return $student->load([
                'applicant',
                'enrollments.course:id,name',
                'classEnrollments.academicClass:id,code',
            ]);
        });

        return new StudentResource($student);
    }

    public function changeStatus(
        Request $request,
        Student $student,
        CampusAccess $campusAccess,
        AuditLogger $auditLogger,
    ): StudentResource {
        $attributes = $request->validate([
            'status' => ['required', 'string', 'in:active,inactive,withdrawn,graduated'],
            'reason' => ['required', 'string', 'max:1000'],
            'effective_on' => ['required', 'date'],
        ]);
        $actor = $this->actor($request);

        $student = DB::transaction(function () use ($student, $actor, $campusAccess, $auditLogger, $attributes, $request): Student {
            $student = $this->studentQuery($actor, $campusAccess)
                ->whereKey($student->id)
                ->lockForUpdate()
                ->firstOrFail();
            $fromStatus = $student->status;
            $toStatus = $attributes['status'];
            $allowedTransitions = [
                Student::STATUS_ACTIVE => [
                    Student::STATUS_INACTIVE,
                    Student::STATUS_WITHDRAWN,
                    Student::STATUS_GRADUATED,
                ],
                Student::STATUS_INACTIVE => [Student::STATUS_ACTIVE],
                Student::STATUS_WITHDRAWN => [],
                Student::STATUS_GRADUATED => [],
            ];

            if (! in_array($toStatus, $allowedTransitions[$fromStatus] ?? [], true)) {
                $message = $fromStatus === Student::STATUS_WITHDRAWN && $toStatus === Student::STATUS_ACTIVE
                    ? 'Reactivating a withdrawn student requires Academy Head approval, which is not yet available.'
                    : "A {$fromStatus} student cannot transition to {$toStatus}.";

                throw ValidationException::withMessages(['status' => [$message]]);
            }

            $student->forceFill([
                'status' => $toStatus,
                'finance_review_required' => $toStatus === Student::STATUS_WITHDRAWN
                    ? true
                    : $student->finance_review_required,
            ])->save();

            if ($toStatus === Student::STATUS_WITHDRAWN) {
                $classEnrollments = $student->classEnrollments()
                    ->whereIn('status', ['active', 'enrolled'])
                    ->lockForUpdate()
                    ->get();

                foreach ($classEnrollments as $classEnrollment) {
                    $fromClassStatus = $classEnrollment->status;
                    $classEnrollment->update([
                        'status' => 'withdrawn',
                        'reason' => $attributes['reason'],
                        'effective_on' => $attributes['effective_on'],
                        'withdrawn_by' => $actor->id,
                    ]);

                    ClassEnrollmentHistory::query()->create([
                        'class_enrollment_id' => $classEnrollment->id,
                        'action' => 'withdrawn',
                        'from_status' => $fromClassStatus,
                        'to_status' => 'withdrawn',
                        'reason' => $attributes['reason'],
                        'changed_by' => $actor->id,
                    ]);
                }

                $student->enrollments()
                    ->where('status', 'active')
                    ->lockForUpdate()
                    ->get()
                    ->each(fn ($enrollment) => $enrollment->update(['status' => 'withdrawn']));
            }

            $auditLogger->record(
                $actor,
                'Students',
                'status_changed',
                'student',
                $student->id,
                beforeValues: ['status' => $fromStatus],
                afterValues: [
                    'status' => $toStatus,
                    'reason' => $attributes['reason'],
                    'effective_on' => $attributes['effective_on'],
                    'finance_review_required' => $student->finance_review_required,
                ],
                request: $request,
            );

            return $student->load('applicant');
        });

        return new StudentResource($student);
    }

    public function reactivateWithdrawn(
        Request $request,
        Student $student,
        CampusAccess $campusAccess,
        AuditLogger $auditLogger,
    ): StudentResource {
        $attributes = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'effective_on' => ['required', 'date'],
        ]);
        $actor = $this->actor($request);

        $student = DB::transaction(function () use ($student, $actor, $campusAccess, $auditLogger, $attributes, $request): Student {
            $student = $this->studentQuery($actor, $campusAccess)
                ->whereKey($student->id)
                ->lockForUpdate()
                ->firstOrFail();
            abort_if(
                $student->status !== Student::STATUS_WITHDRAWN,
                409,
                'Only withdrawn students can be reactivated.',
            );

            $student->forceFill(['status' => Student::STATUS_ACTIVE])->save();
            $auditLogger->record(
                $actor,
                'Students',
                'student_reactivated',
                'student',
                $student->id,
                beforeValues: ['status' => Student::STATUS_WITHDRAWN],
                afterValues: [
                    'status' => Student::STATUS_ACTIVE,
                    'approval_reason' => $attributes['reason'],
                    'effective_on' => $attributes['effective_on'],
                    'finance_review_required' => $student->finance_review_required,
                ],
                request: $request,
            );

            return $student->load('applicant');
        });

        return new StudentResource($student);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function findDuplicate(array $attributes): ?Student
    {
        if (blank($attributes['email'] ?? null)
            && (blank($attributes['phone'] ?? null) || blank($attributes['date_of_birth'] ?? null))) {
            return null;
        }

        return Student::query()
            ->with('applicant')
            ->whereHas('applicant', function (Builder $applicants) use ($attributes): void {
                $applicants->where(function (Builder $duplicates) use ($attributes): void {
                    if (filled($attributes['email'] ?? null)) {
                        $duplicates->whereRaw('LOWER(email) = ?', [mb_strtolower($attributes['email'])]);
                    }

                    if (filled($attributes['phone'] ?? null) && filled($attributes['date_of_birth'] ?? null)) {
                        $duplicates->orWhere(function (Builder $phoneAndDate) use ($attributes): void {
                            $phoneAndDate->where('phone', $attributes['phone'])
                                ->whereDate('date_of_birth', $attributes['date_of_birth']);
                        });
                    }
                });
            })
            ->orderBy('id')
            ->first();
    }

    /**
     * @return Builder<Student>
     */
    private function studentQuery(User $actor, CampusAccess $campusAccess): Builder
    {
        $query = Student::query();

        if (! $actor->isBootstrapAdministrator()) {
            $query->whereIn('campus_id', $campusAccess->queryFor($actor)->select('campuses.id'));
        }

        return $query;
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, Response::HTTP_UNAUTHORIZED);

        return $actor;
    }
}
