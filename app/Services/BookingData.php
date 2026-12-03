<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Document;
use Illuminate\Validation\Rule;

class BookingData
{
    public static function rules(): array
    {
        return [
            'category' => ['required', Rule::in(Booking::CATEGORIES)],
            'title' => ['required', 'string', 'max:255'],
            'provider' => ['nullable', 'string', 'max:255'],
            'booking_reference' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'decimal:0,2', 'between:0,99999999.99'],
            'deposit_amount' => ['bail', 'nullable', 'numeric', 'decimal:0,2', 'min:0.01', 'lt:amount'],
            'currency' => ['required', Rule::in(Booking::CURRENCIES)],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'booking_status' => ['required', Rule::in(Booking::BOOKING_STATUSES)],
            'payment_status' => ['required', Rule::in(Booking::PAYMENT_STATUSES)],
            'due_date' => ['nullable', 'date'],
            'cancellation_deadline' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
        ];
    }

    public static function forReview(array $data): array
    {
        return [
            'category' => in_array($data['category'] ?? '', Booking::CATEGORIES, true) ? $data['category'] : null,
            'title' => self::clean($data['title'] ?? '') ?: null,
            'provider' => self::clean($data['provider'] ?? '') ?: null,
            'booking_reference' => self::clean($data['booking_reference'] ?? '') ?: null,
            'amount' => is_numeric($data['amount'] ?? null) ? $data['amount'] : null,
            'deposit_amount' => is_numeric($data['deposit_amount'] ?? null) ? $data['deposit_amount'] : null,
            'currency' => in_array($data['currency'] ?? '', Booking::CURRENCIES, true) ? $data['currency'] : null,
            'start_date' => self::date($data['start_date'] ?? ''),
            'end_date' => self::date($data['end_date'] ?? ''),
            'booking_status' => in_array($data['booking_status'] ?? '', Booking::BOOKING_STATUSES, true) ? $data['booking_status'] : null,
            'payment_status' => in_array($data['payment_status'] ?? '', Booking::PAYMENT_STATUSES, true) ? $data['payment_status'] : null,
            'due_date' => self::date($data['due_date'] ?? ''),
            'cancellation_deadline' => self::date($data['cancellation_deadline'] ?? ''),
            'notes' => self::clean($data['notes'] ?? '') ?: null,
        ];
    }

    public static function extractionFields(): array
    {
        $text = ['type' => 'string'];
        $number = ['type' => ['number', 'null']];
        $choice = fn (array $values) => ['type' => ['string', 'null'], 'enum' => [...$values, null]];

        return [
            'category' => $choice(Booking::CATEGORIES), 'title' => $text, 'provider' => $text,
            'booking_reference' => $text, 'amount' => $number, 'deposit_amount' => $number,
            'currency' => $choice(Booking::CURRENCIES), 'start_date' => $text, 'end_date' => $text,
            'booking_status' => $choice(Booking::BOOKING_STATUSES), 'payment_status' => $choice(Booking::PAYMENT_STATUSES),
            'due_date' => $text, 'cancellation_deadline' => $text, 'notes' => $text,
            'document_title' => $text, 'document_type' => $choice(Document::TYPES),
            'source_excerpt' => $text, 'flight_segments' => BookingFlightImporter::schema(),
        ];
    }

    public static function extractionInstructions(): string
    {
        return 'Verwende nur belegte Angaben. Fehlende Zahlen, Währung und Status als null, fehlenden Text und Daten als leeren String liefern. '
            .'amount ist der Gesamtpreis. Nur bei ausdrücklich kostenloser Buchung 0 angeben. deposit_amount ist die nachweislich bezahlte Anzahlung. '
            .'Buchungszeitraum und Zahlungs- oder Stornofrist nur aus dem Beleg übernehmen, Datumsformat YYYY-MM-DD. '
            .'source_excerpt enthält eine kurze wörtliche Fundstelle zu Preis, Anzahlung oder Termin, falls vorhanden.';
    }

    public static function clean(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    public static function date(mixed $value): ?string
    {
        $value = self::clean($value);

        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $value : null;
    }
}
