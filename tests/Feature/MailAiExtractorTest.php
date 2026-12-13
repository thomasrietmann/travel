<?php

namespace Tests\Feature;

use App\Models\Trip;
use App\Models\User;
use App\Services\MailAiExtractor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class MailAiExtractorTest extends TestCase
{
    public function test_mail_and_attachments_are_extracted_in_one_request_without_the_users_travel_history(): void
    {
        config(['ai.openai.api_key' => 'test-only', 'ai.openai.model' => 'configured-model']);
        $user = User::factory()->create();
        Trip::factory()->for($user)->create(['title' => 'private-trip-987', 'destination' => 'unrelated-city-123']);
        $data = [
            'trip_title' => 'Kurzreise', 'trip_type' => 'citytrip', 'trip_destination' => '', 'trip_start_date' => '', 'trip_end_date' => '',
            'create_booking' => true, 'category' => null, 'title' => 'Eintritt', 'provider' => '', 'booking_reference' => 'R-123',
            'amount' => 24, 'deposit_amount' => null, 'currency' => 'CHF', 'start_date' => '', 'end_date' => '',
            'booking_status' => null, 'payment_status' => null, 'due_date' => '', 'cancellation_deadline' => '', 'notes' => '',
            'document_title' => '', 'document_type' => null, 'source_excerpt' => 'Eintritt CHF 24', 'flight_segments' => [],
        ];
        Http::fake(['api.openai.com/v1/responses' => Http::response([
            'status' => 'completed',
            'output' => [
                ['type' => 'reasoning', 'summary' => []],
                ['type' => 'message', 'phase' => 'commentary', 'content' => [['type' => 'output_text', 'text' => 'Auswertung läuft.']]],
                ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($data)]]],
            ],
        ])]);

        $result = app(MailAiExtractor::class)->extract($user, 'Betreff-987', 'Eintritt CHF 24', [
            ['filename' => 'private-name-123.pdf', 'mime_type' => 'application/pdf', 'contents' => '%PDF-1.7'],
            ['filename' => 'ticket.png', 'mime_type' => 'image/png', 'contents' => 'ticket-image'],
        ]);

        $this->assertSame($data, $result);
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $this->assertSame('configured-model', $request['model']);
            $this->assertFalse($request['store']);
            $this->assertTrue($request['text']['format']['strict']);
            $this->assertArrayNotHasKey('trip_id', $request['text']['format']['schema']['properties']);
            $this->assertStringNotContainsString('private-trip-987', $request->body());
            $this->assertStringNotContainsString('unrelated-city-123', $request->body());
            $this->assertStringNotContainsString('private-name-123', $request->body());
            $this->assertStringNotContainsString('Betreff-987', $request['instructions']);
            $this->assertSame('user', $request['input'][0]['role']);
            $content = $request['input'][0]['content'];
            $this->assertStringContainsString('Betreff-987', $content[0]['text']);
            $this->assertStringContainsString('Eintritt CHF 24', $content[0]['text']);
            $this->assertSame(['type' => 'input_file', 'filename' => 'Beleg-1.pdf', 'file_data' => 'data:application/pdf;base64,'.base64_encode('%PDF-1.7')], $content[1]);
            $this->assertSame(['type' => 'input_image', 'image_url' => 'data:image/png;base64,'.base64_encode('ticket-image')], $content[2]);

            return true;
        });
    }

    #[DataProvider('unusableResponses')]
    public function test_unusable_responses_cannot_create_a_mail_extraction(string $status, array $content, string $message): void
    {
        config(['ai.openai.api_key' => 'test-only']);
        Http::fake(['api.openai.com/v1/responses' => Http::response([
            'status' => $status, 'output' => [['type' => 'message', 'content' => $content]],
        ])]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        app(MailAiExtractor::class)->extract(User::factory()->create(), 'Ticket', 'Eintritt CHF 24', []);
    }

    public static function unusableResponses(): array
    {
        return [
            'incomplete' => ['incomplete', [['type' => 'output_text', 'text' => '{"title":"Eintritt"}']], 'nicht vollständig auswerten'],
            'refusal' => ['completed', [['type' => 'refusal', 'refusal' => 'private response']], 'abgelehnt'],
            'incomplete schema' => ['completed', [['type' => 'output_text', 'text' => '{"trip_id":123}']], 'keine vollständigen Buchungsdaten'],
        ];
    }
}
