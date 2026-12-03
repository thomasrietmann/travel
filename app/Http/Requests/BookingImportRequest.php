<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BookingImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('trip'));
    }

    public function rules(): array
    {
        return [
            'booking_documents' => ['required', 'array', 'min:1', 'max:3'],
        ];
    }

    public function messages(): array
    {
        return [
            'booking_documents.required' => 'Bitte mindestens eine Datei auswählen.',
            'booking_documents.array' => 'Bitte eine oder mehrere Dateien auswählen.',
            'booking_documents.max' => 'Wähle höchstens drei Dateien pro Durchgang.',
        ];
    }
}
