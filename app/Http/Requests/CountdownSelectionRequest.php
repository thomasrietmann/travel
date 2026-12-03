<?php

namespace App\Http\Requests;

use App\Models\Trip;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CountdownSelectionRequest extends FormRequest
{
    public function rules(): array
    {
        return ['trip_ids' => ['sometimes', 'array'], 'trip_ids.*' => ['integer', 'distinct'], 'include_birthdays' => ['sometimes', 'boolean']];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $ids = $this->tripIds();
            if (! $ids && ! $this->boolean('include_birthdays')) {
                $validator->errors()->add('trip_ids', 'Wähle mindestens eine Reise oder die Geburtstage aus.');
            } elseif (Trip::upcomingFor($this->user())->whereKey($ids)->count() !== count($ids)) {
                $validator->errors()->add('trip_ids', 'Eine gewählte Reise ist nicht mehr verfügbar. Bitte prüfe die Auswahl.');
            }
        }];
    }

    public function tripIds(): array
    {
        return array_values(array_map('intval', $this->input('trip_ids', [])));
    }

    protected function getRedirectUrl(): string
    {
        return route('settings.index').'#countdown';
    }
}
