<?php

namespace App\Services\Students;

use App\Models\Campus;
use App\Models\Student;
use App\Models\User;
use App\Services\Authorization\CampusAccess;
use Illuminate\Database\Eloquent\Builder;

class StudentDirectory
{
    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Student>
     */
    public function queryFor(User $actor, CampusAccess $campusAccess, array $filters): Builder
    {
        $query = Student::query()
            ->with([
                'applicant:id,first_name,last_name,email,phone,date_of_birth,gender,guardian_name,guardian_phone',
                'enrollments.course:id,name',
                'classEnrollments.academicClass:id,code',
                'groups' => fn ($groups) => $groups
                    ->wherePivotNull('left_at')
                    ->whereNull('student_groups.archived_at'),
            ]);

        $query->whereIn('campus_id', $actor->isBootstrapAdministrator()
            ? Campus::query()->select('id')
            : $campusAccess->queryFor($actor)->select('campuses.id'));

        if (isset($filters['campus_id'])) {
            $query->where('campus_id', $filters['campus_id']);
        }
        if (isset($filters['campus_scope_ids'])) {
            $query->whereIn('campus_id', $filters['campus_scope_ids']);
        }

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

        if (isset($filters['cohort_id'])) {
            $query->whereHas('groups', fn (Builder $groups): Builder => $groups
                ->where('student_groups.id', $filters['cohort_id'])
                ->where('student_groups.type', 'cohort')
                ->whereNull('student_groups.archived_at')
                ->whereNull('student_group_memberships.left_at'));
        }

        if (isset($filters['search'])) {
            $this->applySearch($query, $filters['search']);
        }

        if (($filters['status'] ?? Student::STATUS_ACTIVE) !== 'all') {
            $query->where('status', $filters['status'] ?? Student::STATUS_ACTIVE);
        }

        return $query;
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
}
