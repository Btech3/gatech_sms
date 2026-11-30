<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CreateInstructorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => Str::lower(trim($email))]);
        }
    }

    public function rules(): array
    {
        return [
            'staff_id' => ['required', 'string', 'max:40', Rule::unique('instructors', 'staff_id')],
            'first_name' => ['required', 'string', 'max:120'],
            'last_name' => ['required', 'string', 'max:120'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique('instructors', 'email'),
                Rule::unique('users', 'email'),
            ],
            'phone' => ['required', 'string', 'max:30'],
            'qualifications' => ['required', 'array', 'min:1', 'max:20'],
            'qualifications.*' => ['required', 'string', 'max:255'],
            'specialisation' => ['required', 'string', 'max:180'],
            'employment_type' => ['required', 'string', 'max:80'],
            'start_date' => ['required', 'date'],
            'create_user_account' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'email.unique' => 'The email address is already associated with an instructor or user.',
        ];
    }
}
