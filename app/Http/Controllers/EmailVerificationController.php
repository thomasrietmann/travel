<?php

namespace App\Http\Controllers;

use App\Models\UserEmailAlias;
use App\Notifications\VerifyAlias;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

class EmailVerificationController extends Controller
{
    public function send(Request $request): RedirectResponse
    {
        if ($request->user()->hasVerifiedEmail()) {
            return back()->with('status', 'Adresse ist bereits bestätigt.');
        }
        try {
            $request->user()->sendEmailVerificationNotification();
        } catch (Throwable $exception) {
            return $this->deliveryFailed($exception);
        }

        return back()->with('status', 'Bestätigungsmail wurde versendet.');
    }

    public function verify(EmailVerificationRequest $request): RedirectResponse
    {
        $request->fulfill();

        return redirect()->route('settings.index')->with('status', 'Adresse wurde bestätigt.');
    }

    public function sendAlias(Request $request, UserEmailAlias $alias): RedirectResponse
    {
        abort_unless($alias->user_id === $request->user()->id, 403);
        if ($alias->verified_at) {
            return back()->with('status', 'Adresse ist bereits bestätigt.');
        }
        try {
            Notification::route('mail', $alias->email)->notify(new VerifyAlias($alias));
        } catch (Throwable $exception) {
            return $this->deliveryFailed($exception);
        }

        return back()->with('status', 'Bestätigungsmail wurde versendet.');
    }

    public function verifyAlias(Request $request, UserEmailAlias $alias, string $hash): RedirectResponse
    {
        abort_unless($alias->user_id === $request->user()->id && hash_equals(sha1($alias->email), $hash), 403);
        $alias->forceFill(['verified_at' => $alias->verified_at ?? now()])->save();

        return redirect()->route('settings.index')->with('status', 'Adresse wurde bestätigt.');
    }

    private function deliveryFailed(Throwable $exception): RedirectResponse
    {
        $message = 'Bestätigungsmail konnte nicht versendet werden.';
        $reference = Str::random(12);
        $settings = ['MAIL_FROM_ADDRESS' => config('mail.from.address')];
        if (config('mail.default') === 'smtp') {
            $settings += [
                'MAIL_HOST' => config('mail.mailers.smtp.host'),
                'MAIL_USERNAME' => config('mail.mailers.smtp.username'),
                'MAIL_PASSWORD' => config('mail.mailers.smtp.password'),
            ];
        }
        $context = [
            'reference' => $reference,
            'exception_class' => $exception::class,
            'missing_settings' => array_keys(array_filter($settings, fn ($value) => blank($value))),
        ];
        // Keep addresses, signed links and SMTP transcripts out of diagnostics.
        if ($exception instanceof TransportExceptionInterface && config('mail.default') === 'smtp') {
            $context['smtp_port'] = (int) config('mail.mailers.smtp.port');
            $host = strtolower((string) config('mail.mailers.smtp.host'));
            if (in_array($host, ['localhost', 'localhost.', '127.0.0.1', '::1', '[::1]'], true)) {
                $context['smtp_host'] = 'loopback';
            }
            $code = $exception->getCode();
            if ($code >= 400 && $code < 600) {
                $context['smtp_code'] = $code;
            } else {
                $detail = strtolower($exception->getMessage());
                $context['smtp_error'] = match (true) {
                    str_contains($detail, 'certificate'), str_contains($detail, 'starttls'), str_contains($detail, 'tls required') => 'tls',
                    str_contains($detail, 'getaddrinfo'), str_contains($detail, 'php_network_getaddresses') => 'dns',
                    str_contains($detail, 'connection refused') => 'connection_refused',
                    str_contains($detail, 'timed out') => 'timeout',
                    default => 'transport',
                };
            }
        }
        try {
            Log::error($message, $context);
        } catch (Throwable) {
            return back()->with('error', $message.' Bitte später erneut versuchen.');
        }

        return back()->with('error', $message.' Bitte nenne der Administration die Referenz '.$reference.'.');
    }
}
