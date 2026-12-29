<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class WebPushTokenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // A Firebase registration token: long, no spaces.
            'token' => ['required', 'string', 'min:20', 'max:500', 'regex:/^\S+$/'],
        ];
    }
}
