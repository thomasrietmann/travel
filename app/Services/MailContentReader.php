<?php

namespace App\Services;

use Illuminate\Support\Str;
use RuntimeException;

class MailContentReader
{
    public const MAX_MAIL_BYTES = 25 * 1024 * 1024;

    private const ATTACHMENT_EXTENSIONS = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function __construct(private readonly ImapMailbox $mailbox) {}

    public function read(int $messageNumber): array
    {
        $structure = $this->mailbox->structure($messageNumber);
        $result = ['html_body' => '', 'attachments' => [], 'inline_images' => [], 'parts' => 0, 'bytes' => 0];
        $body = $this->collectPart($messageNumber, $structure, '', $result);
        foreach ($result['inline_images'] as [$cid, $mimeType, $contents]) {
            if ($body === '' || stripos($result['html_body'], 'cid:'.$cid) === false) {
                $this->collectAttachment(null, $mimeType, $contents, $result);
            }
        }

        return [
            'body' => $body,
            'html_body' => trim($result['html_body']),
            'attachments' => $result['attachments'],
        ];
    }

    private function collectPart(int $messageNumber, object $part, string $partNumber, array &$result): string
    {
        if (++$result['parts'] > 100 || substr_count($partNumber, '.') > 10 || (int) ($part->bytes ?? 0) > 20 * 1024 * 1024) {
            throw new RuntimeException('MIME-Grenze überschritten.');
        }
        $mimeType = $this->mimeType($part);
        if ($mimeType === 'message/rfc822' && isset($part->parts[0])) {
            // PHP wraps the enclosed body's root. Its multipart children are sections N.1, N.2, ...
            $inner = $part->parts[0];
            $section = $partNumber === '' ? '1' : $partNumber;
            $innerNumber = ($inner->type ?? null) === 1 ? $section : $section.'.1';

            return $this->collectPart($messageNumber, $inner, $innerNumber, $result);
        }
        if (($part->type ?? null) === 1 && isset($part->parts)) {
            return $this->multipartText($messageNumber, $part, $partNumber, $result);
        }

        $rawBody = $this->mailbox->body($messageNumber, $partNumber);
        $result['bytes'] += strlen($rawBody);
        if ($result['bytes'] > self::MAX_MAIL_BYTES) {
            throw new RuntimeException('Mail ist zu gross.');
        }
        $body = $this->decodeBody($rawBody, (int) ($part->encoding ?? 0));
        $filename = $this->partFilename($part);
        $explicitAttachment = Str::lower($part->disposition ?? '') === 'attachment';
        $cid = trim((string) ($part->id ?? ''), '<> ');
        if ($filename === null && ! $explicitAttachment && $cid !== '' && ($part->type ?? null) === 5 && isset(self::ATTACHMENT_EXTENSIONS[$mimeType])) {
            // Decide whether a single pixel is a tracking image once the HTML is available.
            $size = @getimagesizefromstring($body);
            if ($size !== false && $size[0] === 1 && $size[1] === 1) {
                $result['inline_images'][] = [$cid, $mimeType, $body];

                return '';
            }
        }
        if ($filename !== null || $explicitAttachment || isset(self::ATTACHMENT_EXTENSIONS[$mimeType])) {
            $this->collectAttachment($filename, $mimeType, $body, $result);

            return '';
        }

        if (($part->type ?? null) === 0) {
            $charset = '';
            foreach ($part->parameters ?? [] as $parameter) {
                if (strtolower($parameter->attribute ?? '') === 'charset') {
                    $charset = (string) $parameter->value;
                    break;
                }
            }
            $body = $this->toUtf8($body, $charset);
            if ($mimeType === 'text/html') {
                $result['html_body'] .= "\n".$body;

                return $this->htmlText($body);
            }

            return trim($body);
        }

        return '';
    }

    private function multipartText(int $messageNumber, object $part, string $partNumber, array &$result): string
    {
        $mimeType = $this->mimeType($part);
        $texts = [];
        $fallback = '';
        foreach ($part->parts as $index => $subPart) {
            $section = $partNumber === '' ? (string) ($index + 1) : $partNumber.'.'.($index + 1);
            $text = $this->collectPart($messageNumber, $subPart, $section, $result);
            if ($text === '') {
                continue;
            }
            if ($mimeType === 'multipart/alternative') {
                if (($subPart->type ?? null) === 0 && ! in_array($this->mimeType($subPart), ['text/plain', 'text/html'], true)) {
                    $fallback = $text;

                    continue;
                }
                // MIME lists alternatives in order of increasing fidelity.
                $texts = [$text];
            } else {
                $texts[] = $text;
            }
        }

        return $texts === [] ? $fallback : implode("\n", $texts);
    }

    private function collectAttachment(?string $filename, string $claimed, string $body, array &$result): void
    {
        $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->buffer($body);
        if (! isset(self::ATTACHMENT_EXTENSIONS[$mimeType])) {
            $extension = Str::lower(pathinfo((string) $filename, PATHINFO_EXTENSION));
            if (isset(self::ATTACHMENT_EXTENSIONS[$claimed]) || in_array($extension, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true)) {
                throw new RuntimeException('Nicht unterstützter Anhang.');
            }

            return;
        }
        if (count($result['attachments']) >= 5 || strlen($body) > 10 * 1024 * 1024) {
            throw new RuntimeException('Anhang-Limit überschritten.');
        }
        // Stored extensions are derived from actual content, never from the mail header.
        $filename = preg_replace('/[\x00-\x1f\x7f]/', '', str_replace('\\', '/', (string) $filename));
        $base = pathinfo(basename($filename), PATHINFO_FILENAME) ?: 'mail-anhang';
        $result['attachments'][] = [
            'filename' => Str::limit($base, 150, '').'.'.self::ATTACHMENT_EXTENSIONS[$mimeType],
            'mime_type' => $mimeType,
            'contents' => $body,
        ];
    }

    private function htmlText(string $html): string
    {
        // Keep layout only as text separators. Remote resources are never loaded.
        $html = preg_replace('~<(head|style|script)\b[^>]*>.*?</\1\s*>~is', '', $html) ?? $html;
        $html = preg_replace('~<(?:br\b[^>]*|/(?:p|div|tr|li|h[1-6])\s*)>~i', "\n", $html) ?? $html;
        $html = preg_replace('~</t[dh]\s*>~i', ' ', $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\h+/u', ' ', $text) ?? $text;

        return trim(preg_replace('/ *(?:\r\n|[\r\n])+ */', "\n", $text) ?? $text);
    }

    private function toUtf8(string $value, string $charset): string
    {
        if (function_exists('iconv') && preg_match('/\A[A-Za-z0-9._:-]{1,64}\z/', $charset)) {
            $converted = @iconv($charset, 'UTF-8', $value);
            if ($converted !== false) {
                return $converted;
            }
        }

        return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }

    private function partFilename(object $part): ?string
    {
        foreach (['dparameters', 'parameters'] as $property) {
            $parameters = array_change_key_case(array_column((array) ($part->{$property} ?? []), 'value', 'attribute'));
            foreach (['filename', 'name'] as $name) {
                $extended = $this->extendedParameter($parameters, $name);
                if ($extended !== '') {
                    return $extended;
                }
                if (isset($parameters[$name]) && $parameters[$name] !== '') {
                    return $this->toUtf8(mb_decode_mimeheader($parameters[$name]), '');
                }
            }
        }

        return null;
    }

    private function extendedParameter(array $parameters, string $name): string
    {
        // RFC 2231 permits one extended value or numbered segments with independent escaping.
        if (isset($parameters[$name.'*'])) {
            $parameters = [$name.'*0*' => $parameters[$name.'*']];
        }
        $charset = '';
        $filename = '';
        for ($index = 0; $index < count($parameters); $index++) {
            $segment = $name.'*'.$index;
            if (isset($parameters[$segment.'*'])) {
                $value = $parameters[$segment.'*'];
                if ($index === 0 && preg_match("/^([^']*)'[^']*'(.*)$/s", $value, $match)) {
                    [, $charset, $value] = $match;
                }
                $filename .= rawurldecode($value);
            } elseif (isset($parameters[$segment])) {
                $filename .= $parameters[$segment];
            } else {
                break;
            }
        }

        return $this->toUtf8($filename, $charset);
    }

    private function mimeType(object $part): string
    {
        $types = ['text', 'multipart', 'message', 'application', 'audio', 'image', 'video', 'other'];
        $type = $types[(int) ($part->type ?? 7)] ?? 'application';
        $subtype = Str::lower($part->subtype ?? 'octet-stream');

        return "{$type}/{$subtype}";
    }

    private function decodeBody(string $body, int $encoding): string
    {
        return match ($encoding) {
            3 => (string) base64_decode($body, true),
            4 => quoted_printable_decode($body),
            default => $body,
        };
    }
}
