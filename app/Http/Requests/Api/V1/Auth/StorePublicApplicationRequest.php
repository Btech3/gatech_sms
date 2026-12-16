<?php

namespace App\Http\Requests\Api\V1\Auth;

use App\Http\Requests\Api\V1\Admin\StoreApplicationRequest;

class StorePublicApplicationRequest extends StoreApplicationRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['submit']);

        return [
            ...$rules,
            'privacy_consent' => ['required', 'accepted'],
            'captcha_token' => ['required', 'string', 'max:2048'],
        ];
    }
}
