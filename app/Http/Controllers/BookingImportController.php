<?php

namespace App\Http\Controllers;

use App\Exceptions\ProcessLockBusy;
use App\Http\Requests\BookingImportRequest;
use App\Models\BookingImport;
use App\Models\ImportedMail;
use App\Models\Trip;
use App\Services\BookingData;
use App\Services\BookingImports;
use App\Services\DocumentStorage;
use App\Services\ProcessLock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class BookingImportController extends Controller
{
    public function index(Request $request): View
    {
        $imports = BookingImport::forUser($request->user())->with('trip')->latest('id')->paginate(25);
        $mailHistory = ImportedMail::where('user_id', $request->user()->id)
            ->whereDoesntHave('draft')->with('trip')->latest('id')->paginate(15, ['*'], 'mail_page');

        return view('imports.index', compact('imports', 'mailHistory'));
    }

    public function store(BookingImportRequest $request, Trip $trip, BookingImports $service): RedirectResponse
    {
        if (! config('ai.openai.api_key')) {
            return redirect()->route('trips.bookings.create', $trip)->with('status', 'Die KI-Erfassung ist zurzeit nicht eingerichtet. Du kannst den Beleg an die manuelle Buchung anhängen.');
        }
        $results = [];
        foreach ($request->all()['booking_documents'] as $file) {
            $name = $file instanceof UploadedFile ? $file->getClientOriginalName() : 'Datei';
            if (! $file instanceof UploadedFile || Validator::make(['file' => $file], ['file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240']])->fails()) {
                $results[] = ['name' => $name, 'message' => 'Datei abgelehnt. Erlaubt sind PDF, JPG, PNG und WebP bis 10 MB.'];

                continue;
            }
            try {
                $results[] = ['name' => $name, 'draft' => $service->stageUpload($request->user(), $trip, $file)];
            } catch (Throwable) {
                $results[] = ['name' => $name, 'message' => 'Beleg konnte nicht übernommen werden. Bitte gezielt erneut versuchen.'];
            }
        }
        // Store every original before the first potentially long-running extraction.
        foreach ($results as $index => $entry) {
            $draft = $entry['draft'] ?? null;
            if (! $draft) {
                continue;
            }
            if ($draft->status === 'processing') {
                try {
                    $service->readWeb($draft);
                } catch (ProcessLockBusy) {
                    $draft->refresh();
                }
            }
            $results[$index] = ['name' => $entry['name'], 'id' => $draft->id, 'message' => $draft->status_label];
        }
        if (count($results) === 1 && isset($results[0]['id'])) {
            return redirect()->route('imports.show', $results[0]['id']);
        }

        return redirect()->route('imports.index')->with('import_results', $results);
    }

    public function show(Request $request, int $import, BookingImports $service): View
    {
        $user = $request->user();
        $draft = BookingImport::forUser($user)->with(['files', 'trip'])->findOrFail($import);
        if (in_array($draft->status, ['confirmed', 'discarded'], true)) {
            return view('imports.show', compact('draft'));
        }

        $data = $draft->extracted ?? [];
        $trips = Trip::editableBy($user)->orderBy('title')->get();
        $candidates = $draft->source === 'mail' ? $service->candidateTrips($user, $data) : collect();
        $choice = $draft->source === 'web' ? $draft->trip_id : $request->query('trip_choice', $candidates->count() === 1 ? $candidates->first()->id : null);
        $choice = is_scalar($choice) ? (string) $choice : '';
        $trip = $trips->find($choice);
        $matches = $trip ? $service->matchingBookings($trip, $draft) : collect();
        $bookings = $trip ? $trip->bookings->sortBy('title') : collect();
        $target = $bookings->firstWhere('id', $request->integer('target_id'));
        $fields = BookingData::forReview($data);
        if ($target) {
            foreach ($fields as $key => $value) {
                if ($value === null) {
                    $fields[$key] = $target->$key instanceof \DateTimeInterface ? $target->$key->format('Y-m-d') : $target->$key;
                }
            }
        }

        return view('imports.show', compact('draft', 'trips', 'candidates', 'choice', 'trip', 'matches', 'bookings', 'target', 'fields'));
    }

    public function file(Request $request, int $import, int $file, DocumentStorage $storage): BinaryFileResponse
    {
        $draft = BookingImport::forUser($request->user())->findOrFail($import);
        $source = $draft->files()->whereNotNull('file_path')->findOrFail($file);
        $path = $storage->locate($source->file_path);
        abort_unless($path && in_array($source->mime_type, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true), 404);

        return response()->file($path, ['Content-Type' => $source->mime_type, 'Content-Disposition' => 'inline']);
    }

    public function confirm(Request $request, int $import, BookingImports $service): RedirectResponse
    {
        $draft = BookingImport::forUser($request->user())->findOrFail($import);
        if ($draft->status !== 'confirmed') {
            $modes = ['new', 'update', 'attach', 'document'];
            $rules = [
                'mode' => ['required', Rule::in($modes)],
                'trip_choice' => [$draft->source === 'mail' ? 'required' : 'nullable', 'string', 'max:20', 'regex:/^(new|[1-9][0-9]*)$/'],
                'new_trip_title' => ['required_if:trip_choice,new', 'nullable', 'string', 'max:255'],
                'new_trip_type' => ['required_if:trip_choice,new', 'nullable', Rule::in(Trip::TYPES)],
                'new_trip_destination' => ['nullable', 'string', 'max:255'],
                'new_trip_start' => ['nullable', 'date'], 'new_trip_end' => ['nullable', 'date', 'after_or_equal:new_trip_start'],
                'target_id' => ['required_if:mode,update,attach', 'nullable', 'integer'],
                'target_version' => ['required_if:mode,update,attach', 'nullable', 'string', 'size:64'],
                'separate_booking' => ['sometimes', 'boolean'], 'apply_segments' => ['sometimes', 'boolean'],
            ];
            if (in_array($request->input('mode'), ['new', 'update'], true)) {
                $rules += BookingData::rules();
                if ($request->input('payment_status') !== 'partially_paid') {
                    $request->merge(['deposit_amount' => null]);
                }
            }
            $values = $request->validate($rules, [
                'required' => 'Bitte diese Angabe prüfen und ergänzen.',
                'end_date.after_or_equal' => 'Das Ende liegt vor dem Beginn.',
                'deposit_amount.lt' => 'Die Anzahlung muss kleiner als der Gesamtpreis sein.',
                'new_trip_title.required_if' => 'Gib der neuen Reise einen Titel.',
            ]);
            try {
                $draft = $service->confirm($request->user(), $draft, $values);
            } catch (ValidationException $error) {
                if (! isset($error->errors()['target_id'])) {
                    throw $error;
                }

                // Rebuild a stale comparison from the latest booking, including its version.
                return redirect()->route('imports.show', [$draft, 'trip_choice' => $values['trip_choice'] ?? null, 'target_id' => $values['target_id']])
                    ->withErrors($error->errors());
            }
        }
        if (! $draft->trip || ! $request->user()->can('view', $draft->trip)) {
            return redirect()->route('imports.index');
        }
        $url = route('trips.show', [$draft->trip_id, 'liste' => 1]).($draft->booking_id ? '#booking-'.$draft->booking_id : '#documents');

        return redirect()->to($url)->with('status', 'Beleg übernommen.');
    }

    public function retry(Request $request, int $import, BookingImports $service): RedirectResponse
    {
        $draft = BookingImport::forUser($request->user())->findOrFail($import);
        abort_unless($draft->source === 'web', 404);
        try {
            $service->readWeb($draft);
        } catch (ProcessLockBusy) {
            return redirect()->route('imports.show', $draft)->with('status', 'Der Beleg wird bereits gelesen.');
        }

        return redirect()->route('imports.show', $draft);
    }

    public function discard(Request $request, int $import, BookingImports $service): RedirectResponse
    {
        $service->discard(BookingImport::forUser($request->user())->findOrFail($import));

        return redirect()->route('imports.index')->with('status', 'Entwurf verworfen.');
    }

    public function retryMail(Request $request, int $mail, ProcessLock $lock): RedirectResponse
    {
        try {
            $lock->run('mail-import-service', function () use ($request, $mail) {
                $record = ImportedMail::where('user_id', $request->user()->id)->findOrFail($mail);
                abort_unless($record->status === 'failed', 409);
                $record->update(['status' => 'pending', 'attempts' => 0]);
            });
        } catch (ProcessLockBusy) {
            return back()->with('status', 'Der Postfachabruf läuft gerade. Versuche es nach dem Abruf erneut.');
        }

        return back()->with('status', 'Die E-Mail wird beim nächsten Postfachabruf erneut geprüft.');
    }
}
