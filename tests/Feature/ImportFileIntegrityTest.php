<?php

namespace Tests\Feature;

use App\Models\BookingImport;
use App\Models\Trip;
use App\Services\DocumentStorage;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class ImportFileIntegrityTest extends TestCase
{
    public function test_preview_and_confirm_use_verified_bytes_when_the_local_copy_conflicts(): void
    {
        $trip = Trip::factory()->create();
        $draft = BookingImport::create(['source' => 'mail', 'user_id' => $trip->user_id, 'status' => 'review', 'title' => 'Rechnung']);
        $path = 'documents/imports/'.$draft->id.'/rechnung.pdf';
        $bytes = "%PDF-1.4\nBeleg aus dem Archiv";
        $source = $draft->files()->create(['name' => 'rechnung.pdf', 'file_path' => $path,
            'mime_type' => 'application/pdf', 'content_hash' => hash('sha256', $bytes)]);
        Storage::disk('local')->put($path, 'andere Datei');
        $this->actingAs($trip->user)->get(route('imports.file', [$draft, $source]))->assertNotFound();
        $values = ['mode' => 'document', 'trip_choice' => (string) $trip->id];
        $this->post(route('imports.confirm', $draft), $values)->assertSessionHasErrors('files');
        $this->assertDatabaseCount('documents', 0);

        $fallback = Storage::fake('archive');
        $fallback->put($path, $bytes);
        config(['filesystems.private_fallback_roots' => [$fallback->path('')]]);
        $preview = $this->get(route('imports.file', [$draft, $source]))->assertOk();
        $this->assertSame($bytes, file_get_contents($preview->baseResponse->getFile()->getPathname()));
        $this->post(route('imports.confirm', $draft), $values)->assertSessionHasNoErrors();
        $document = $trip->documents()->sole();
        $this->assertNotSame($path, $document->file_path);
        $this->assertSame($bytes, Storage::disk('local')->get($document->file_path));
        $this->assertDatabaseMissing('document_file_deletions', ['file_path' => $path]);
        config(['filesystems.private_fallback_roots' => []]);
        $download = $this->get(route('documents.download', $document))->assertDownload();
        $this->assertSame($bytes, file_get_contents($download->baseResponse->getFile()->getPathname()));
        $this->post(route('imports.confirm', $draft), $values)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('documents', 1);
    }

    public function test_outer_rollback_tracks_a_verified_copy_made_by_a_nested_confirmation(): void
    {
        $storage = app(DocumentStorage::class);
        $path = 'documents/imports/1/rechnung.pdf';
        $bytes = "%PDF-1.4\nBeleg";
        Storage::disk('public')->put($path, $bytes);
        $hash = hash('sha256', $bytes);
        $copiedPath = null;
        try {
            $storage->transaction(function () use ($storage, $path, $hash, &$copiedPath) {
                $copiedPath = $storage->transaction(fn () => $storage->retainVerified($path, $storage->locateVerified($path, $hash), $hash));
                throw new RuntimeException('Import abgebrochen');
            });
            $this->fail('Der Import muss zurückgerollt werden.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Import abgebrochen', $exception->getMessage());
        }
        $this->assertDatabaseHas('document_file_deletions', ['file_path' => $copiedPath]);
        $this->assertDatabaseMissing('document_file_deletions', ['file_path' => $path]);
        $storage->cleanup();
        Storage::disk('local')->assertMissing($copiedPath);
        $this->assertSame($bytes, Storage::disk('public')->get($path));
    }
}
