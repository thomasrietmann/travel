<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ShareTripRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('share', $this->route('trip'));
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->email)) {
            $this->merge(['email' => strtolower(trim($this->email))]);
        }
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email', Rule::exists('users', 'email')->where('is_admin', false)],
            'role' => ['required', 'in:reader,editor'],
        ];
    }

    public function messages(): array
    {
        return ['email.exists' => 'Unter dieser Adresse gibt es kein Reisekonto.', 'role.required' => 'Wähle eine Rolle für die Freigabe.'];
    }
}
