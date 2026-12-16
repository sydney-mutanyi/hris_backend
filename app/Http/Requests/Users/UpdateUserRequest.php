<?php

namespace App\Http\Requests\Users;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('user'));
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            // Only an account that never had an address may stay without one.
            'email' => [
                $this->route('user')->email === null ? 'nullable' : 'required',
                'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->route('user')),
            ],
        ];
    }
}
