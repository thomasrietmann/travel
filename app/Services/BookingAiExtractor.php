<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Trip;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use RuntimeException;

class BookingAiExtractor
{
    use UsesOpenAi;

    public function extract(Trip $trip, UploadedFile $file, ?Booking $booking = null): array
    {
        if (! config('ai.openai.api_key')) {
            throw new RuntimeException('OPENAI_API_KEY ist nicht gesetzt.');
        }

        app(AiBudget::class)->consume(request()->user()?->id ?? $trip->user_id);

        $uploadedFileId = null;

        try {
            $content = [
                ['type' => 'input_text', 'text' => $this->prompt($trip, $booking)],
            ];

            if (Str::startsWith((string) $file->getMimeType(), 'image/')) {
                $content[] = [
                    'type' => 'input_image',
                    'image_url' => sprintf(
                        'data:%s;base64,%s',
                        $file->getMimeType(),
                        base64_encode(file_get_contents($file->getRealPath()))
                    ),
                ];
            } else {
                $uploadedFileId = $this->uploadFile($file);
                $content[] = [
                    'type' => 'input_file',
                    'file_id' => $uploadedFileId,
                ];
            }

            $response = $this->client()->post('https://api.openai.com/v1/responses', [
                'store' => false,
                'model' => config('ai.openai.model'),
                'input' => [
                    [
                        'role' => 'user',
                        'content' => $content,
                    ],
                ],
                'text' => [
                    'format' => [
                        'type' => 'json_schema',
                        'name' => 'tripcontrol_booking_import',
                        'strict' => true,
                        'schema' => $this->schema(),
                    ],
                ],
            ]);

            if ($response->failed()) {
                throw new RuntimeException('OpenAI konnte das Dokument nicht auswerten.');
            }

            $json = $this->outputText($response->json());
            $data = json_decode($json, true);

            if (! is_array($data)) {
                throw new RuntimeException('OpenAI lieferte keine lesbaren Buchungsdaten.');
            }

            return $data;
        } finally {
            if ($uploadedFileId) {
                $this->deleteUploadedFile($uploadedFileId);
            }
        }
    }

    private function uploadFile(UploadedFile $file): string
    {
        $response = $this->client()
            ->attach('file', file_get_contents($file->getRealPath()), $file->getClientOriginalName())
            ->post('https://api.openai.com/v1/files', [
                'purpose' => 'user_data',
                'expires_after[anchor]' => 'created_at',
                'expires_after[seconds]' => 3600,
            ]);

        if ($response->failed() || ! $response->json('id')) {
            throw new RuntimeException('Upload zu OpenAI ist fehlgeschlagen.');
        }

        return $response->json('id');
    }

    private function prompt(Trip $trip, ?Booking $booking): string
    {
        return implode("\n", [
            'Extrahiere aus dem Dokument oder Screenshot eine Reisebuchung fuer TripControl.',
            'Antworte ausschliesslich mit JSON nach Schema.',
            BookingData::extractionInstructions(),
            BookingFlightImporter::prompt(),
            'Bestehende Buchung, falls angegeben. flight_segments nur fuer diese Buchung liefern:',
            'Buchung: '.($booking?->title ?? ''),
            'Buchungsreferenz: '.($booking?->booking_reference ?? ''),
            'Reise-Kontext:',
            'Titel: '.$trip->title,
            'Destination: '.($trip->destination ?: ''),
            'Startdatum: '.$trip->start_date?->toDateString(),
            'Enddatum: '.$trip->end_date?->toDateString(),
        ]);
    }

    private function schema(): array
    {
        $fields = BookingData::extractionFields();

        return ['type' => 'object', 'additionalProperties' => false, 'properties' => $fields, 'required' => array_keys($fields)];
    }
}
