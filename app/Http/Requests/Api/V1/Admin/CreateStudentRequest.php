<?php

namespace App\Http\Requests\Api\V1\Admin;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

class CreateStudentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'first_name' => ['required', 'string', 'max:120'],
            'last_name' => ['required', 'string', 'max:120'],
            'date_of_birth' => ['required', 'date', 'before_or_equal:today'],
            'gender' => ['required', 'string', 'max:30'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^(?=(?:\D*\d){7,15}\D*$)\+?[0-9\s().-]+$/'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'guardian_name' => ['nullable', 'string', 'max:180'],
            'guardian_phone' => ['nullable', 'string', 'max:30', 'regex:/^(?=(?:\D*\d){7,15}\D*$)\+?[0-9\s().-]+$/'],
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

                if (Carbon::parse($this->input('date_of_birth'))->age < 18) {
                    if (blank($this->input('guardian_name'))) {
                        $validator->errors()->add('guardian_name', 'A guardian name is required for students under 18.');
                    }

                    if (blank($this->input('guardian_phone'))) {
                        $validator->errors()->add('guardian_phone', 'A guardian phone is required for students under 18.');
                    }
                }
            },
        ];
    }
}
