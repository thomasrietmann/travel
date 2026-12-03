<?php

namespace App\Http\Requests;

use App\Models\Document;
use App\Services\BookingData;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BookingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('trip') ?? $this->route('booking'));
    }

    protected function prepareForValidation(): void
    {
        $cancelled = $this->input('booking_status') === 'cancelled';
        $this->merge([
            'cancellation_fee' => $cancelled ? $this->input('cancellation_fee') : null,
            'refund_amount' => $cancelled ? $this->input('refund_amount') : null,
            'fee_settled' => $cancelled && $this->filled('cancellation_fee') && $this->boolean('fee_settled'),
            'refund_received' => $cancelled && $this->filled('refund_amount') && $this->boolean('refund_received'),
        ]);
        if ($this->input('payment_status') !== 'partially_paid') {
            $this->merge(['deposit_amount' => null]);
        }
    }

    public function rules(): array
    {
        return [
            ...BookingData::rules(),
            'cancellation_fee' => ['nullable', 'decimal:0,2', 'between:0,99999999.99'],
            'refund_amount' => ['nullable', 'decimal:0,2', 'between:0,99999999.99'],
            'fee_settled' => ['boolean'],
            'refund_received' => ['boolean'],
            'document_title' => ['nullable', 'string', 'max:255'],
            'document_type' => ['nullable', Rule::in(Document::TYPES)],
            'document_file' => ['nullable', 'file', 'mimes:'.DocumentRequest::ALLOWED_FILE_TYPES, 'max:10240'],
            'document_notes' => ['nullable', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'end_date.after_or_equal' => 'Das Ende liegt vor dem Beginn. Bitte prüfe beide Buchungsdaten.',
            'deposit_amount.numeric' => 'Gib die Anzahlung als Zahl ein.',
            'deposit_amount.decimal' => 'Die Anzahlung darf höchstens zwei Nachkommastellen haben.',
            'deposit_amount.min' => 'Die Anzahlung muss grösser als null sein.',
            'deposit_amount.lt' => 'Die Anzahlung muss kleiner als der Buchungsbetrag sein.',
            'document_file.mimes' => 'Erlaubt sind PDF, JPG, PNG und WebP.',
        ];
    }
}
