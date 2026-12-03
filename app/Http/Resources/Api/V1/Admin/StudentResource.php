<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\Applicant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $applicant = $this->whenLoaded('applicant');

        return [
            'id' => $this->id,
            'student_number' => $this->student_number,
            'name' => $applicant instanceof Applicant
                ? trim($applicant->first_name.' '.$applicant->last_name)
                : null,
            'first_name' => $applicant instanceof Applicant ? $applicant->first_name : null,
            'last_name' => $applicant instanceof Applicant ? $applicant->last_name : null,
            'email' => $applicant instanceof Applicant ? $applicant->email : null,
            'phone' => $applicant instanceof Applicant ? $applicant->phone : null,
            'date_of_birth' => $applicant instanceof Applicant
                ? $applicant->date_of_birth?->toDateString()
                : null,
            'gender' => $applicant instanceof Applicant ? $applicant->gender : null,
            'guardian_name' => $applicant instanceof Applicant ? $applicant->guardian_name : null,
            'guardian_phone' => $applicant instanceof Applicant ? $applicant->guardian_phone : null,
            'campus_id' => $this->campus_id,
            'status' => $this->status,
            'updated_at' => $this->updated_at?->toIso8601String(),
            'enrollments' => $this->whenLoaded('enrollments', fn (): array => $this->enrollments
                ->map(fn ($enrollment): array => [
                    'course_id' => $enrollment->course_id,
                    'course_name' => $enrollment->course?->name,
                    'intake_id' => $enrollment->intake_id,
                    'status' => $enrollment->status,
                ])->all()),
            'classes' => $this->whenLoaded('classEnrollments', fn (): array => $this->classEnrollments
                ->map(fn ($enrollment): array => [
                    'class_id' => $enrollment->class_id,
                    'class_code' => $enrollment->academicClass?->code,
                    'status' => $enrollment->status,
                ])->all()),
            'groups' => $this->whenLoaded('groups', fn (): array => $this->groups
                ->map(fn ($group): array => [
                    'id' => $group->id,
                    'name' => $group->name,
                    'type' => $group->type,
                ])->all()),
            $this->mergeWhen($request->user()?->hasPermission('Payments.View') ?? false, [
                'finance_review_required' => $this->finance_review_required,
                'has_outstanding_balance' => (bool) $this->getAttribute('has_outstanding_balance'),
                'outstanding_balance_by_currency' => $this->getAttribute('outstanding_balance_by_currency') ?? [],
            ]),
        ];
    }
}
