<?php

namespace App\Services\Admissions;

use App\Models\Application;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Student;
use App\Models\StudentDocument;

class CoursePrerequisiteEligibility
{
    /**
     * @return list<string>
     */
    public function unmetHardRequirements(
        Course $course,
        ?Student $student,
        ?Application $application = null,
    ): array {
        return $this->unmetRequirements($course, $student, 'hard', $application);
    }

    /**
     * @return list<string>
     */
    public function unmetSoftRequirements(Course $course, Student $student): array
    {
        return $this->unmetRequirements($course, $student, 'soft', null);
    }

    /**
     * @return list<string>
     */
    private function unmetRequirements(
        Course $course,
        ?Student $student,
        string $severity,
        ?Application $application,
    ): array {
        $requirements = $course->prerequisites()->where('severity', $severity)->get();
        $completedCourseIds = $student === null
            ? []
            : Enrollment::query()
                ->where('student_id', $student->id)
                ->where('status', 'completed')
                ->pluck('course_id')
                ->map(fn ($courseId): int => (int) $courseId)
                ->all();
        $verifiedQualifications = collect();
        if ($application !== null) {
            $verifiedQualifications = $verifiedQualifications->merge(
                $application->documents()
                    ->whereIn('document_type', ['certificate', 'transcript'])
                    ->where('verification_status', 'verified')
                    ->whereHas('application', fn ($query) => $query->whereNotNull('previous_qualification'))
                    ->with('application:id,previous_qualification')
                    ->get()
                    ->pluck('application.previous_qualification'),
            );
        }
        if ($student !== null) {
            $verifiedQualifications = $verifiedQualifications->merge(
                StudentDocument::query()
                    ->where('student_id', $student->id)
                    ->whereIn('document_type', ['certificate', 'transcript'])
                    ->where('verification_status', 'verified')
                    ->whereHas('applicationDocument.application', fn ($query) => $query->whereNotNull('previous_qualification'))
                    ->with('applicationDocument.application:id,previous_qualification')
                    ->get()
                    ->pluck('applicationDocument.application.previous_qualification'),
            );
        }
        $verifiedQualifications = $verifiedQualifications
            ->filter(fn (mixed $qualification): bool => is_string($qualification) && trim($qualification) !== '')
            ->map(fn (string $qualification): string => mb_strtolower(trim($qualification)))
            ->unique()
            ->all();

        return $requirements
            ->filter(function ($requirement) use (
                $completedCourseIds,
                $verifiedQualifications,
            ): bool {
                if ($requirement->prerequisite_course_id === null) {
                    $requiredQualification = mb_strtolower(trim((string) $requirement->qualification));

                    return $requiredQualification === ''
                        || ! in_array($requiredQualification, $verifiedQualifications, true);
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
