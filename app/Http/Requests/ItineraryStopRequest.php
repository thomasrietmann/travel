<?php

namespace App\Http\Requests;

use App\Models\ItineraryStop;
use App\Services\ItineraryStopData;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ItineraryStopRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('trip'));
    }

    protected function prepareForValidation(): void
    {
        $stop = $this->route('stop');
        $kind = $this->input('kind', $stop?->kind ?? 'stop');
        $this->merge(['kind' => $kind]);

        if ($kind === 'drive' && ! $this->filled('title')) {
            $this->merge(['title' => $stop?->title ?? 'Autofahrt']);
        }
        if ($kind === 'activity') {
            $this->merge([
                'end_time' => $this->input('end_time'),
                'end_date' => $this->input('end_date') ?? ($this->filled('end_time') ? $this->input('start_date') : null),
            ]);
        }
    }

    public function rules(): array
    {
        $kind = $this->input('kind');
        $stop = $this->route('stop');
        $unused = ['bail', 'prohibited', 'exclude'];

        $rules = [
            ...ItineraryStopData::rules(),
            'kind' => ['bail', 'required', 'string', Rule::in($stop ? [$stop->kind] : ItineraryStop::KINDS)],
            'booking_id' => ! $stop && $kind === 'stop'
                ? ['bail', 'nullable', 'integer', Rule::exists('bookings', 'id')->where('trip_id', $this->route('trip')->id)]
                : $unused,
            'distance_km' => $kind === 'drive' ? ['bail', 'nullable', 'decimal:0,2', 'between:0,999999.99'] : $unused,
            'duration_minutes' => $kind === 'drive' ? ['bail', 'nullable', 'integer', 'min:1', 'max:4294967295'] : $unused,
            'notes' => $kind === 'activity' ? ['nullable', 'string', 'max:4000'] : $unused,
        ];
        if ($kind === 'drive') {
            $rules['start_location'] = $rules['end_location'] = ['required', 'string', 'max:255'];
            $rules['end_date'] = $rules['end_time'] = $rules['end_timezone'] = $unused;
        } elseif ($kind === 'activity') {
            $rules['end_location'] = $rules['end_timezone'] = $unused;
            $rules['end_date'] = ['nullable', 'date_format:Y-m-d', 'same:start_date', 'prohibited_if:end_time,null'];
        }

        return $rules;
    }

    public function after(): array
    {
        if ($this->input('kind') !== 'activity') {
            return [ItineraryStopData::validateEnd(...)];
        }

        return [function (Validator $validator): void {
            if ($validator->errors()->isEmpty() && $this->filled(['start_time', 'end_time']) && $this->input('end_time') < $this->input('start_time')) {
                $validator->errors()->add('end_time', 'Das Ende der Aktivität liegt vor dem Beginn.');
            }
        }];
    }

    public function messages(): array
    {
        return [
            'booking_id.exists' => 'Wähle eine Buchung dieser Reise.',
            'booking_id.prohibited' => 'Dieser Eintrag kann hier keiner Buchung zugeordnet werden.',
            'kind.in' => 'Wähle eine gültige Art des Eintrags. Beim Bearbeiten ist diese festgelegt.',
            'title.required' => 'Gib eine Bezeichnung ein.',
            'start_date.required' => 'Wähle einen Reisetag.',
            'start_location.required' => 'Gib den Startort der Fahrt ein.',
            'end_location.required' => 'Gib das Ziel der Fahrt ein.',
            'distance_km.decimal' => 'Gib die Distanz in Kilometern mit höchstens zwei Nachkommastellen ein.',
            'distance_km.between' => 'Die Distanz muss zwischen 0 und 999999,99 km liegen.',
            'duration_minutes.integer' => 'Gib die Fahrzeit in ganzen Minuten ein.',
            'duration_minutes.min' => 'Die Fahrzeit muss mindestens eine Minute betragen.',
            'duration_minutes.max' => 'Die eingegebene Fahrzeit ist zu gross.',
            'notes.max' => 'Die Notizen dürfen höchstens 4000 Zeichen lang sein.',
            'end_date.same' => 'Gib die Endzeit der Aktivität für denselben Reisetag ein.',
            'end_date.prohibited_if' => 'Gib für das Ende der Aktivität auch die Uhrzeit an.',
            '*.prohibited' => 'Dieses Feld gehört nicht zu dieser Art von Eintrag.',
            '*.date_format' => 'Prüfe das eingegebene Datum oder die Uhrzeit.',
            '*.timezone' => 'Wähle eine gültige Zeitzone, z. B. Europe/Zurich.',
            'end_date.required_with' => 'Gib auch das Ortsdatum am Ziel ein.',
        ];
    }
}
