<?php

namespace App\Http\Requests\Account;

use Illuminate\Foundation\Http\FormRequest;

class ChangePasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string'],
            // Same strength bar as signup — Argon2id hashing happens
            // automatically via the User model's password cast/mutator
            // (already wired for signup/accept-invite; unchanged here).
            'new_password' => ['required', 'string', 'min:10', 'confirmed'],
            // Security (audit R-06): the refresh token of THIS device, so its session survives the password
            // change while every other session is ended. Optional: without it all sessions are ended.
            'refresh_token' => ['nullable', 'string', 'max:200'],
        ];
    }
}
