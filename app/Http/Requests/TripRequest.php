<?php

namespace App\Http\Requests;

use App\Models\Trip;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TripRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->route('trip') || $this->user()->can('update', $this->route('trip'));
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(Trip::TYPES)],
            'destination' => ['nullable', 'string', 'max:255'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'status' => ['required', Rule::in(Trip::STATUSES)],
            'notes' => ['nullable', 'string'],
        ];
    }

    public function messages(): array
    {
        return ['end_date.after_or_equal' => 'Das Ende liegt vor dem Beginn. Bitte prüfe beide Reisedaten.'];
    }
}
