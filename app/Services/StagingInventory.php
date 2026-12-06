<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class StagingInventory
{
    private const TABLES = ['users', 'user_email_aliases', 'user_birthdays', 'trips', 'trip_user', 'bookings', 'tasks', 'documents', 'imported_mails'];

    /** Read-only fingerprint of business rows and referenced document bytes. Pause all writers first. */
    public function capture(?array $baseline = null): array
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new RuntimeException('APP_KEY fehlt.');
        }
        $tables = self::TABLES;
        foreach (['itinerary_stops', 'booking_flight_extractions', 'booking_imports', 'booking_import_files', 'trip_planning_drafts'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if ($baseline !== null && ! array_key_exists($table, $baseline['tables'] ?? []) && ! DB::table($table)->exists()) {
                // An older inventory remains comparable while an additive table is empty.
                continue;
            }
            $tables[] = $table;
        }
        if ($baseline !== null && (($baseline['format'] ?? null) !== 1
            || array_keys($baseline['tables'] ?? []) !== $tables)) {
            throw new RuntimeException('Ungültiges Inventarformat.');
        }
        $result = ['format' => 1, 'key_fingerprint' => hash_hmac('sha256', 'tripcontrol-staging-inventory-v1', $key), 'tables' => [], 'documents' => []];
        foreach ($tables as $table) {
            $available = Schema::getColumnListing($table);
            $columns = $baseline === null ? $available : ($baseline['tables'][$table]['columns'] ?? []);
            if (! is_array($columns) || $columns === [] || ! in_array('id', $columns, true)
                || array_diff($columns, $available) !== []) {
                throw new RuntimeException('Bestandsschema fehlt oder wurde verändert: '.$table);
            }
            // A baseline selects its original columns, so additive migrations remain comparable.
            $digest = hash_init('sha256', HASH_HMAC, $key);
            $count = 0;
            foreach (DB::table($table)->select($columns)->orderBy('id')->cursor() as $row) {
                $values = array_map(fn ($value) => $value === null ? null : base64_encode((string) $value), array_values((array) $row));
                hash_update($digest, json_encode($values, JSON_THROW_ON_ERROR)."\n");
                $count++;
            }
            $result['tables'][$table] = ['columns' => $columns, 'count' => $count, 'hmac_sha256' => hash_final($digest)];
        }
        $storage = app(DocumentStorage::class);
        foreach (DB::table('documents')->orderBy('id')->cursor() as $document) {
            $paths = $storage->paths($document->file_path);
            $hashes = array_unique(array_map($storage->checksum(...), $paths));
            if (count($hashes) !== 1) {
                throw new RuntimeException('Dokument fehlt oder Kopien widersprechen sich; ID '.$document->id);
            }
            $result['documents'][(string) $document->id] = array_values($hashes)[0];
        }

        if (in_array('booking_import_files', $tables, true)) {
            foreach (DB::table('booking_import_files')->whereNotNull('file_path')->cursor() as $file) {
                $location = $storage->locate($file->file_path);
                if (! $location || ! hash_equals($file->content_hash, $storage->checksum($location))) {
                    throw new RuntimeException('Beleg im persönlichen Eingang fehlt oder wurde verändert. ID '.$file->id);
                }
            }
        }

        return $result;
    }
}
