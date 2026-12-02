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
use App\Services\Students\StudentNumberGenerator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class StudentController extends Controller
{
    public function index(Request $request, CampusAccess $campusAccess): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'string', 'in:all,active,inactive,withdrawn,graduated'],
            'course_id' => ['sometimes', 'integer'],
            'class_id' => ['sometimes', 'integer'],
            'search' => ['sometimes', 'string', 'min:2', 'max:100'],
            'sort_by' => ['sometimes', 'string', 'in:student_number,status,created_at'],
            'sort_direction' => ['sometimes', 'string', 'in:asc,desc'],
            'per_page' => ['sometimes', 'integer', 'in:25,50,100'],
        ]);
        if ($request->query->has('cohort_id')) {
            throw ValidationException::withMessages([
                'cohort_id' => ['Cohort filtering is not available until cohort management is implemented.'],
            ]);
        }
        $actor = $this->actor($request);
        $query = $this->studentQuery($actor, $campusAccess)
            ->with([
                'applicant:id,first_name,last_name,email,phone,date_of_birth,gender,guardian_name,guardian_phone',
                'enrollments.course:id,name',
                'classEnrollments.academicClass:id,code',
            ]);

        $this->applyFilters($query, $filters);

        if (($filters['status'] ?? Student::STATUS_ACTIVE) !== 'all') {
            $query->where('status', $filters['status'] ?? Student::STATUS_ACTIVE);
        }

        $query->orderBy(
            $filters['sort_by'] ?? 'created_at',
            $filters['sort_direction'] ?? 'desc',
        )->orderBy('id');

        $statusCounts = $this->studentQuery($actor, $campusAccess)
            ->selectRaw('status, COUNT(*) AS aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $statusCounts = collect(Student::STATUSES)
            ->mapWithKeys(fn (string $status): array => [$status => (int) ($statusCounts[$status] ?? 0)])
            ->prepend((int) $statusCounts->sum(), 'all');

        return StudentResource::collection(
            $query->paginate($filters['per_page'] ?? 25),
        )->additional(['status_counts' => $statusCounts]);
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
    ): StudentResource {
        $actor = $this->actor($request);
        $student = $this->studentQuery($actor, $campusAccess)
            ->with([
                'applicant',
                'enrollments.course:id,name',
                'classEnrollments.academicClass:id,code',
            ])
            ->whereKey($student->id)
            ->firstOrFail();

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

        $student = DB::transaction(function () use ($student, $actor, $campusAccess, $auditLogger, $attributes, $request): Student {
            $student = $this->studentQuery($actor, $campusAccess)
                ->with('applicant')
                ->whereKey($student->id)
                ->lockForUpdate()
                ->firstOrFail();
            $applicant = $student->applicant;
            $before = [];

            foreach (array_keys($attributes) as $attribute) {
                $before[$attribute] = $applicant->getRawOriginal($attribute);
            }

            $applicant->fill($attributes);
            $changes = $applicant->getDirty();

            if ($changes !== []) {
                $applicant->save();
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
                    $classEnrollment->update([
                        'status' => 'withdrawn',
                        'reason' => $attributes['reason'],
                        'effective_on' => $attributes['effective_on'],
                        'withdrawn_by' => $actor->id,
                    ]);

                    ClassEnrollmentHistory::query()->create([
                        'class_enrollment_id' => $classEnrollment->id,
                        'action' => 'withdrawn',
                        'from_status' => 'active',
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

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        if (isset($filters['course_id'])) {
            $query->whereHas('enrollments', fn (Builder $enrollments): Builder => $enrollments
                ->where('course_id', $filters['course_id'])
                ->where('status', 'active'));
        }

        if (isset($filters['class_id'])) {
            $query->whereHas('classEnrollments', fn (Builder $enrollments): Builder => $enrollments
                ->where('class_id', $filters['class_id'])
                ->where('status', 'enrolled'));
        }

        if (isset($filters['search'])) {
            $this->applySearch($query, $filters['search']);
        }
    }

    private function applySearch(Builder $query, string $search): void
    {
        $pattern = '%'.mb_strtolower(trim($search)).'%';
        $nameParts = preg_split('/\s+/', trim($search), 3) ?: [];

        $query->where(function (Builder $students) use ($pattern, $nameParts): void {
            $students->whereRaw('LOWER(student_number) LIKE ?', [$pattern])
                ->orWhereHas('applicant', function (Builder $applicants) use ($pattern, $nameParts): void {
                    $applicants->whereRaw('LOWER(first_name) LIKE ?', [$pattern])
                        ->orWhereRaw('LOWER(last_name) LIKE ?', [$pattern])
                        ->orWhereRaw('LOWER(COALESCE(email, \'\')) LIKE ?', [$pattern])
                        ->orWhereRaw('LOWER(phone) LIKE ?', [$pattern]);

                    if (count($nameParts) >= 2) {
                        $firstName = '%'.mb_strtolower($nameParts[0]).'%';
                        $lastName = '%'.mb_strtolower($nameParts[1]).'%';
                        $applicants->orWhere(function (Builder $names) use ($firstName, $lastName): void {
                            $names->whereRaw('LOWER(first_name) LIKE ?', [$firstName])
                                ->whereRaw('LOWER(last_name) LIKE ?', [$lastName]);
                        })->orWhere(function (Builder $names) use ($firstName, $lastName): void {
                            $names->whereRaw('LOWER(first_name) LIKE ?', [$lastName])
                                ->whereRaw('LOWER(last_name) LIKE ?', [$firstName]);
                        });
                    }
                });
        });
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
