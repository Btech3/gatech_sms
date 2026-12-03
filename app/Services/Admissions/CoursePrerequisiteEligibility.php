<?php

namespace App\Services\Admissions;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Student;

class CoursePrerequisiteEligibility
{
    /**
     * @return list<string>
     */
    public function unmetHardRequirements(Course $course, ?Student $student): array
    {
        return $this->unmetRequirements($course, $student, 'hard');
    }

    /**
     * @return list<string>
     */
    public function unmetSoftRequirements(Course $course, Student $student): array
    {
        return $this->unmetRequirements($course, $student, 'soft');
    }

    /**
     * @return list<string>
     */
    private function unmetRequirements(Course $course, ?Student $student, string $severity): array
    {
        $requirements = $course->prerequisites()->where('severity', $severity)->get();
        $completedCourseIds = $student === null
            ? []
            : Enrollment::query()
                ->where('student_id', $student->id)
                ->where('status', 'completed')
                ->pluck('course_id')
                ->map(fn ($courseId): int => (int) $courseId)
                ->all();

        return $requirements
            ->filter(function ($requirement) use ($completedCourseIds): bool {
                if ($requirement->prerequisite_course_id === null) {
                    return true;
                }

                return ! in_array((int) $requirement->prerequisite_course_id, $completedCourseIds, true);
            })
            ->map(function ($requirement): string {
                if ($requirement->prerequisite_course_id !== null) {
                    return 'course:'.$requirement->prerequisite_course_id;
                }

                return 'qualification:'.($requirement->qualification ?? 'unverified');
            })
            ->values()
            ->all();
    }
}
