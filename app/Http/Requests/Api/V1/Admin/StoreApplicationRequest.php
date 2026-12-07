<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

class StoreApplicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }
    }

    public function rules(): array
    {
        return [
            'intake_id' => ['required', 'integer', 'exists:intakes,id'],
            'course_id' => ['sometimes', 'nullable', 'integer', 'exists:courses,id'],
            'first_name' => ['required', 'string', 'max:120'],
            'last_name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^(?=(?:\\D*\\d){7,15}\\D*$)\\+?[0-9\\s().-]+$/'],
            'date_of_birth' => ['sometimes', 'nullable', 'date', 'before:today'],
            'guardian_name' => ['sometimes', 'nullable', 'string', 'max:180'],
            'guardian_phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^(?=(?:\\D*\\d){7,15}\\D*$)\\+?[0-9\\s().-]+$/'],
            'previous_qualification' => ['sometimes', 'nullable', 'string', 'max:180'],
            'submit' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('date_of_birth') || blank($this->input('date_of_birth'))) {
                    return;
                }

                if (Carbon::parse($this->input('date_of_birth'))->age < 18) {
                    if (blank($this->input('guardian_name'))) {
                        $validator->errors()->add('guardian_name', 'A guardian name is required for applicants under 18.');
                    }

                    if (blank($this->input('guardian_phone'))) {
                        $validator->errors()->add('guardian_phone', 'A guardian phone is required for applicants under 18.');
                    }
                }
            },
        ];
    }
}
