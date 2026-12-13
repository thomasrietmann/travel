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
use App\Services\IncomingMailImporter;
use App\Services\MailTripMatcher;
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

    public function show(Request $request, int $import, BookingImports $service, MailTripMatcher $matcher): View
    {
        $user = $request->user();
        $draft = BookingImport::forUser($user)->with(['files', 'trip'])->findOrFail($import);
        if (in_array($draft->status, ['confirmed', 'discarded'], true)) {
            return view('imports.show', compact('draft'));
        }

        $data = $draft->extracted ?? [];
        $trips = Trip::editableBy($user)->orderBy('title')->get();
        $candidates = $draft->source === 'mail' ? $matcher->candidateTrips($user, $data) : collect();
        $newTrip = $draft->source === 'mail' && $candidates->isEmpty() ? ($matcher->automaticChoice($user, $data) ?? []) : [];
        $suggested = $candidates->count() === 1 ? $candidates->first()->id : ($newTrip['trip_choice'] ?? null);
        $choice = $draft->source === 'web' ? $draft->trip_id : $request->query('trip_choice', $suggested);
        $choice = is_scalar($choice) ? (string) $choice : '';
        $trip = $trips->find($choice);
        $verifiedPaths = $service->verifiedFilePaths($draft);
        $matches = $trip ? $service->matchingBookings($trip, $draft, $verifiedPaths) : collect();
        $bookings = $trip ? $trip->bookings->sortBy('title') : collect();
        $target = $bookings->firstWhere('id', $request->integer('target_id'));
        $fields = BookingData::forReview($data);
        if ($choice === 'new') {
            $newTrip += [
                'new_trip_title' => $data['trip_title'] ?? null, 'new_trip_destination' => $data['trip_destination'] ?? null,
                'new_trip_type' => ($data['trip_type'] ?? null) ?: 'other',
                'new_trip_start' => ($data['trip_start_date'] ?? null) ?: $fields['start_date'],
                'new_trip_end' => ($data['trip_end_date'] ?? null) ?: $fields['end_date'],
            ];
        }
        if ($target) {
            foreach ($fields as $key => $value) {
                if ($value === null) {
                    $fields[$key] = $target->$key instanceof \DateTimeInterface ? $target->$key->format('Y-m-d') : $target->$key;
                }
            }
        }

        return view('imports.show', compact('draft', 'trips', 'candidates', 'newTrip', 'choice', 'trip', 'verifiedPaths', 'matches', 'bookings', 'target', 'fields'));
    }

    public function file(Request $request, int $import, int $file, DocumentStorage $storage): BinaryFileResponse
    {
        $draft = BookingImport::forUser($request->user())->findOrFail($import);
        $source = $draft->files()->whereNotNull('file_path')->findOrFail($file);
        $path = $storage->locateVerified($source->file_path, $source->content_hash);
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
                'mail_text_for_file' => ['nullable', 'integer', 'min:1'],
                'original_files' => ['sometimes', 'array', 'max:6'],
                'original_files.*' => ['nullable', 'file', 'max:10240'],
            ];
            if (in_array($request->input('mode'), ['new', 'update'], true)) {
                $rules += BookingData::rules();
                if ($request->input('payment_status') !== 'partially_paid') {
                    $request->merge(['deposit_amount' => null]);
                }
            }
            try {
                $values = $request->validate($rules, [
                    'required' => 'Bitte diese Angabe prüfen und ergänzen.',
                    'end_date.after_or_equal' => 'Das Ende liegt vor dem Beginn.',
                    'deposit_amount.lt' => 'Die Anzahlung muss kleiner als der Gesamtpreis sein.',
                    'new_trip_title.required_if' => 'Gib der neuen Reise einen Titel.',
                ]);
                $draft = $service->confirm($request->user(), $draft, $values);
            } catch (ValidationException $error) {
                // The embedded PDF may be the last GET in this session.
                $url = route('imports.show', [$draft,
                    'trip_choice' => $request->input('trip_choice') === 'new' ? 'new' : ($request->integer('trip_choice') ?: null),
                    'target_id' => $request->integer('target_id') ?: null,
                ]);
                if (isset($values) && isset($error->errors()['target_id'])) {
                    // Reload the latest booking data and version after a stale comparison.
                    return redirect()->to($url)->withErrors($error->errors());
                }

                throw $error->redirectTo($url);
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

    public function retryMail(Request $request, int $mail, IncomingMailImporter $importer): RedirectResponse
    {
        try {
            abort_unless($importer->releaseForRetry($mail, $request->user()), 409);
        } catch (ProcessLockBusy) {
            return back()->with('status', 'Der Postfachabruf läuft gerade. Versuche es nach dem Abruf erneut.');
        }

        return back()->with('status', 'Die E-Mail wird beim nächsten Postfachabruf erneut geprüft.');
    }
}
