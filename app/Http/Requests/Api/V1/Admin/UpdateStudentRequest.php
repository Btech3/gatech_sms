<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateStudentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $student = $this->route('student');

        return [
            'expected_updated_at' => ['sometimes', 'date'],
            'first_name' => ['sometimes', 'required', 'string', 'max:120'],
            'last_name' => ['sometimes', 'required', 'string', 'max:120'],
            'date_of_birth' => ['sometimes', 'required', 'date', 'before_or_equal:today'],
            'gender' => ['sometimes', 'required', 'string', 'max:30'],
            'phone' => ['sometimes', 'required', 'string', 'max:30', 'regex:/^(?=(?:\D*\d){7,15}\D*$)\+?[0-9\s().-]+$/'],
            'email' => [
                'sometimes',
                'nullable',
                'string',
                'email',
                'max:255',
                Rule::unique('applicants', 'email')->ignore($student?->applicant_id),
            ],
            'guardian_name' => ['sometimes', 'nullable', 'string', 'max:180'],
            'guardian_phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^(?=(?:\D*\d){7,15}\D*$)\+?[0-9\s().-]+$/'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => Str::lower(trim($email)) ?: null]);
        }
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('date_of_birth')) {
                    return;
                }

                $student = $this->route('student');
                $applicant = $student?->applicant;
                $dateOfBirth = $this->input('date_of_birth', $applicant?->date_of_birth);

                if ($dateOfBirth === null || Carbon::parse($dateOfBirth)->age >= 18) {
                    return;
                }

                if (blank($this->input('guardian_name', $applicant?->guardian_name))) {
                    $validator->errors()->add('guardian_name', 'A guardian name is required for students under 18.');
                }

                if (blank($this->input('guardian_phone', $applicant?->guardian_phone))) {
                    $validator->errors()->add('guardian_phone', 'A guardian phone is required for students under 18.');
                }
            },
        ];
    }
}
