<?php

use App\Models\User;
use App\Services\EmailIdentity;
use App\Services\IncomingMailImporter;
use App\Services\MailImportLogger;
use App\Services\PlanningSession;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

Artisan::command('routing:check', function () {
    $routing = new \App\Services\DriveRouting;
    foreach ([
        'Fahrstrecke mit festen Kartenpunkten' => ['47.3781, 8.5402', '47.3664, 8.5476'],
        'Ortssuche und Fahrstrecke' => ['Bahnhofstrasse 1, Zürich, Schweiz', 'Bahnhofplatz 1, Zürich, Schweiz'],
    ] as $label => [$from, $to]) {
        $route = $routing->measure($from, $to);
        if (! $route) {
            $this->error($label.' · '.$routing->failure);
            return 1;
        }
        $this->info($label.' · '.$route['distance_km'].' km · '.$route['duration_minutes'].' Min.');
    }
    return 0;
})->purpose('Prüft die konfigurierte Routenberechnung mit öffentlichen Beispielorten');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('mail:import {--limit= : Maximale Anzahl Mails fuer diesen Lauf}', function () {
    $logger = app(MailImportLogger::class);

    $logger->info('Email-Import per Artisan wurde gestartet.');

    try {
        $stats = app(IncomingMailImporter::class)->import((int) ($this->option('limit') ?: 0));
    } catch (Throwable $exception) {
        $this->error($logger->reportFailure('Email-Import per Artisan ist fehlgeschlagen.', $exception));

        return 1;
    }

    $logger->info('Email-Import per Artisan wurde abgeschlossen.', $stats);

    $this->info("{$stats['booked']} Buchungen direkt erfasst.");
    $this->info(($stats['imported'] - $stats['booked']).' Mails zur Prüfung bereitgestellt.');
    $this->info("{$stats['ignored']} Mails ignoriert.");

    if ($stats['failed'] > 0) {
        $this->warn("{$stats['failed']} Mails konnten nicht importiert werden.");

        return 1;
    }
    if ($stats['deferred'] > 0) {
        $this->warn("{$stats['deferred']} Mails warten auf Wiederholung oder Klärung.");

        return 1;
    }

    return 0;
})->purpose('Import forwarded travel mails from the configured mailbox');

Artisan::command('admin:create {email} {--name=Administrator}', function () {
    $email = mb_strtolower(trim($this->argument('email')));
    if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $this->error('Ungültige E-Mail-Adresse.');

        return 1;
    }
    $password = $this->secret('Neues Admin-Passwort (mindestens 12 Zeichen)');
    if (strlen((string) $password) < 12 || $password !== $this->secret('Passwort wiederholen')) {
        $this->error('Passwörter stimmen nicht überein oder sind zu kurz.');

        return 1;
    }
    app(EmailIdentity::class)->create($email, fn (string $email) => User::query()->create([
        'name' => $this->option('name'), 'email' => $email,
        'password' => Hash::make($password), 'is_admin' => true,
    ]));
    $this->info('Neues Administratorkonto erstellt.');

    return 0;
})->purpose('Create a new administrator without modifying existing users');

Artisan::command('mail:retry {id}', function () {
    if (! ctype_digit((string) $this->argument('id')) || ! app(IncomingMailImporter::class)->releaseForRetry((int) $this->argument('id'))) {
        $this->error('Dieser Import kann nicht erneut freigegeben werden.');

        return 1;
    }
    $this->info('Import für einen weiteren Abruf freigegeben. Die Mail muss noch im überwachten Postfach liegen.');

    return 0;
})->purpose('Retry a retained mail after resolving its error');

Artisan::command('planner:cleanup', function (PlanningSession $sessions) {
    $ids = DB::table('planning_session_cleanup')
        ->where('retry_after', '<=', now())->orderBy('retry_after')->limit(50)->pluck('session_id');
    $ok = true;
    foreach ($ids as $id) {
        $ok = $sessions->delete($id) && $ok;
    }
    return $ok ? 0 : 1;
})->purpose('Ausstehende OpenAI-Planungssitzungen löschen')->everyFiveMinutes()->withoutOverlapping();
