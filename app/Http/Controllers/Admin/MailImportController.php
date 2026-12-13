<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ProcessLockBusy;
use App\Http\Controllers\Controller;
use App\Models\ImportedMail;
use App\Services\IncomingMailImporter;
use App\Services\MailImportLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use Throwable;

class MailImportController extends Controller
{
    public function __construct(private readonly MailImportLogger $logger) {}

    public function index(): View
    {
        return view('admin.mail_import.index', [
            'imports' => ImportedMail::query()->latest('updated_at')->latest('id')->simplePaginate(50, ['id', 'status', 'attempts', 'updated_at']),
            'logLines' => $this->logger->lastLines(),
            'logPath' => $this->logger->path(),
        ]);
    }

    public function retry(int $mail, IncomingMailImporter $importer): RedirectResponse
    {
        try {
            $released = $importer->releaseForRetry($mail);
        } catch (ProcessLockBusy) {
            return to_route('admin.mail-import.index')->with('error', 'Der Postfachabruf läuft gerade. Versuche es nach dem Abruf erneut.');
        }
        if (! $released) {
            return to_route('admin.mail-import.index')->with('error', 'Dieser Import kann nicht erneut freigegeben werden.');
        }
        $this->logger->info('Mail erneut zum Abruf freigegeben.', ['admin_user_id' => request()->user()->id, 'imported_mail_id' => $mail]);

        return to_route('admin.mail-import.index')->with('status', 'Die E-Mail ist für einen weiteren Abruf freigegeben.');
    }

    public function store(IncomingMailImporter $importer): RedirectResponse
    {
        $this->logger->info('Manueller Email-Import wurde gestartet.', [
            'admin_user_id' => request()->user()?->id,
        ]);

        try {
            $stats = $importer->import(1);

            $this->logger->info('Manueller Email-Import wurde abgeschlossen.', $stats);

            $review = $stats['imported'] - $stats['booked'];

            return redirect()
                ->route('admin.mail-import.index')
                ->with('status', "{$stats['booked']} Buchungen direkt erfasst, {$review} Mails zur Prüfung bereitgestellt, {$stats['ignored']} ignoriert, {$stats['failed']} fehlgeschlagen, {$stats['deferred']} zurückgestellt.");
        } catch (Throwable $exception) {
            $message = $this->logger->reportFailure('Manueller Email-Import ist fehlgeschlagen.', $exception);

            return redirect()
                ->route('admin.mail-import.index')
                ->with('error', $message);
        }
    }
}
