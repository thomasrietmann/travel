<?php

namespace Tests\Unit;

use App\Services\ImapMailbox;
use App\Services\MailContentReader;
use PHPUnit\Framework\TestCase;

class MailContentReaderTest extends TestCase
{
    public function test_forwarded_message_retains_original_booking_text_and_pdf_once(): void
    {
        $alternative = (object) ['type' => 1, 'subtype' => 'ALTERNATIVE', 'parts' => [
            (object) ['type' => 0, 'subtype' => 'PLAIN'],
            (object) ['type' => 0, 'subtype' => 'HTML', 'encoding' => 4, 'parameters' => [
                (object) ['attribute' => 'CHARSET', 'value' => 'cp1252'],
            ]],
            (object) ['type' => 0, 'subtype' => 'CALENDAR'],
        ]];
        $pdf = (object) ['type' => 3, 'subtype' => 'PDF', 'encoding' => 3, 'dparameters' => [
            (object) ['attribute' => 'filename', 'value' => 'fallback.pdf'],
            (object) ['attribute' => 'filename*1', 'value' => ' Ticket.pdf'],
            (object) ['attribute' => 'filename*0*', 'value' => "utf-8''Z%C3%BCrich"],
        ]];
        $original = (object) ['type' => 2, 'subtype' => 'RFC822', 'disposition' => 'attachment', 'parts' => [
            (object) ['type' => 1, 'subtype' => 'MIXED', 'parts' => [$alternative, $pdf]],
        ]];
        $structure = (object) ['type' => 1, 'subtype' => 'MIXED', 'parts' => [
            (object) ['type' => 0, 'subtype' => 'PLAIN'], $original,
        ]];
        $message = $this->read($structure, [
            '1' => 'Meine Buchung',
            '2.1.1' => 'Kurzfassung der Bestätigung',
            '2.1.2' => '<head><style>p{color:red}</style></head><table><tr><td>Z=FCrich</td><td>09:20</td></tr></table><p>Hotel &amp; Spa<br>15.&nbsp;Mai</p><script>ignored()</script>',
            '2.1.3' => 'BEGIN:VCALENDAR',
            '2.2' => base64_encode("%PDF-1.4\nTicket"),
        ]);

        $this->assertSame("Meine Buchung\nZürich 09:20\nHotel & Spa\n15. Mai", $message['body']);
        $this->assertSame([['filename' => 'Zürich Ticket.pdf', 'mime_type' => 'application/pdf', 'contents' => "%PDF-1.4\nTicket"]], $message['attachments']);
    }

    public function test_embedded_single_part_and_unknown_charset_produce_utf8_text(): void
    {
        $message = $this->read((object) ['type' => 2, 'subtype' => 'RFC822', 'parts' => [
            (object) ['type' => 0, 'subtype' => 'PLAIN', 'parameters' => [
                (object) ['attribute' => 'charset', 'value' => 'unknown'],
            ]],
        ]], ['1.1' => "Billet Z\xFCrich"]);

        $this->assertSame('Billet Zürich', $message['body']);
    }

    public function test_empty_html_falls_back_to_the_plain_alternative(): void
    {
        $message = $this->read((object) ['type' => 1, 'subtype' => 'alternative', 'parts' => [
            (object) ['type' => 0, 'subtype' => 'plain', 'encoding' => 3],
            (object) ['type' => 0, 'subtype' => 'html'],
        ]], ['1' => base64_encode('0'), '2' => '<html><head><title>Mail</title></head><body><br /></body></html>']);

        $this->assertSame('0', $message['body']);
    }

    public function test_unnamed_image_is_kept_as_the_message_or_as_the_only_content_of_an_html_mail(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMBAAXjG1cAAAAASUVORK5CYII=');
        $image = (object) ['type' => 5, 'subtype' => 'PNG'];
        $main = $this->read($image, ['' => $png]);
        $this->assertSame([['filename' => 'mail-anhang.png', 'mime_type' => 'image/png', 'contents' => $png]], $main['attachments']);

        $image->disposition = 'inline';
        $image->id = '<image-1>';
        $related = (object) ['type' => 1, 'subtype' => 'RELATED', 'parts' => [$image, (object) ['type' => 0, 'subtype' => 'HTML']]];
        $imageOnly = $this->read($related, ['1' => $png, '2' => '<img src="cid:image-1">']);
        $this->assertSame($main['attachments'], $imageOnly['attachments']);

        $withPixel = $this->read($related, ['1' => $png, '2' => '<p>Abfahrt 09:00</p><img src="cid:image-1">']);
        $this->assertSame([], $withPixel['attachments']);
        $this->assertSame('Abfahrt 09:00', $withPixel['body']);
    }

    public function test_a_small_inline_barcode_is_kept_alongside_the_ticket_text(): void
    {
        // A 113 × 24 pixel grayscale PNG containing a synthetic EAN-13 barcode.
        $barcode = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAHEAAAAYCAAAAADo7k2eAAAAQUlEQVR4nO3N0Q0AIAhDwe6/NCIN4KcDPE0ETfEUvZQ7T7mRmyruo55voEPasac4PLf9chxERERERERERETEX/EA2UNZ+4008RUAAAAASUVORK5CYII=');
        $related = (object) ['type' => 1, 'subtype' => 'RELATED', 'parts' => [
            (object) ['type' => 0, 'subtype' => 'HTML'],
            (object) ['type' => 5, 'subtype' => 'PNG', 'disposition' => 'inline', 'id' => '<ticket>'],
        ]];
        $message = $this->read($related, ['1' => '<p>Ihr Ticket</p><img src="cid:ticket">', '2' => $barcode]);

        $this->assertSame('Ihr Ticket', $message['body']);
        $this->assertSame([['filename' => 'mail-anhang.png', 'mime_type' => 'image/png', 'contents' => $barcode]], $message['attachments']);
    }

    private function read(object $structure, array $bodies): array
    {
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox->method('structure')->with(7)->willReturn($structure);
        $mailbox->method('body')->willReturnCallback(fn (int $uid, string $section): string => $bodies[$section]);

        return (new MailContentReader($mailbox))->read(7);
    }
}
