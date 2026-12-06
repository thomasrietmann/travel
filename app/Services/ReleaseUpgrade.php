<?php

namespace App\Services;

use DomainException;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReleaseUpgrade
{
    public const MIGRATIONS = [
        '2026_10_24_000001_create_document_file_deletions_table',
        '2026_10_24_000002_add_email_identity_security',
        '2026_11_21_000001_add_deposit_amount_to_bookings_table',
        '2026_11_21_000002_create_itinerary_stops_table',
        '2026_11_21_000003_create_booking_flight_extractions_table',
        '2026_12_03_000001_add_cancellation_amounts_to_bookings',
        '2026_12_03_000002_create_booking_imports',
        '2026_12_03_000003_add_share_roles_and_countdown_selection',
        '2026_12_06_000001_add_planning_fields_to_itinerary_stops',
        '2026_12_06_000002_create_trip_planning_drafts',
        '2026_12_06_000003_create_planning_session_cleanup',
    ];

    /** Refuse a fresh install, unexpected migrations, or a partially applied MySQL DDL change. */
    public function plan(): array
    {
        $migrator = app(Migrator::class);
        $repository = $migrator->getRepository();
        if (! $repository->repositoryExists()) {
            throw new DomainException('Keine bestehende Migrationshistorie. Dieses Skript ist nur für Bestandsinstallationen.');
        }
        $files = $migrator->getMigrationFiles(database_path('migrations'));
        $ran = $repository->getRan();
        $pending = array_values(array_diff(array_keys($files), $ran));
        if (array_diff(self::MIGRATIONS, array_keys($files)) !== []
            || array_diff($pending, self::MIGRATIONS) !== [] || array_diff($ran, array_keys($files)) !== []) {
            throw new DomainException('Unerwarteter Migrationsstand. Alten Release und Schema zuerst abgleichen.');
        }
        $first = Schema::hasTable('document_file_deletions');
        $second = [
            Schema::hasTable('email_identity_lock'),
            Schema::hasColumn('user_email_aliases', 'verified_at'),
            Schema::hasColumn('imported_mails', 'attempts'),
        ];
        $cancellation = array_map(fn ($field) => Schema::hasColumn('bookings', $field), ['cancellation_fee', 'fee_settled', 'refund_amount', 'refund_received']);
        $imports = [Schema::hasTable('booking_imports'), Schema::hasTable('booking_import_files')];
        $sharing = [Schema::hasColumn('trip_user', 'role'), Schema::hasColumn('users', 'countdown_trip_ids'), Schema::hasColumn('users', 'countdown_birthdays')];
        $planning = array_map(fn ($field) => Schema::hasColumn('itinerary_stops', $field), ['kind', 'distance_km', 'duration_minutes', 'notes']);
        $drafts = [Schema::hasTable('trip_planning_drafts'), Schema::hasColumn('itinerary_stops', 'planning_category'), Schema::hasColumn('itinerary_stops', 'planning_sources')];
        if ($first !== in_array(self::MIGRATIONS[0], $ran, true)
            || $second !== array_fill(0, 3, in_array(self::MIGRATIONS[1], $ran, true))
            || Schema::hasColumn('bookings', 'deposit_amount') !== in_array(self::MIGRATIONS[2], $ran, true)
            || Schema::hasTable('itinerary_stops') !== in_array(self::MIGRATIONS[3], $ran, true)
            || Schema::hasTable('booking_flight_extractions') !== in_array(self::MIGRATIONS[4], $ran, true)
            || $cancellation !== array_fill(0, 4, in_array(self::MIGRATIONS[5], $ran, true))
            || $imports !== array_fill(0, 2, in_array(self::MIGRATIONS[6], $ran, true))
            || $sharing !== array_fill(0, 3, in_array(self::MIGRATIONS[7], $ran, true))
            || $planning !== array_fill(0, 4, in_array(self::MIGRATIONS[8], $ran, true))
            || $drafts !== array_fill(0, 3, in_array(self::MIGRATIONS[9], $ran, true))
            || Schema::hasTable('planning_session_cleanup') !== in_array(self::MIGRATIONS[10], $ran, true)) {
            throw new DomainException('Partielle oder fremde Schemaänderung erkannt. Nicht blind wiederholen; Schema und migrations-Tabelle prüfen.');
        }
        if ($second[0] && ! DB::table('email_identity_lock')->where('id', 1)->exists()) {
            throw new DomainException('Mailidentitäts-Sperrzeile fehlt. Zustand vor Wiederholung manuell klären.');
        }

        return $pending;
    }

    public function evidenceDirectory(string $directory): string
    {
        $real = realpath($directory);
        $project = realpath(base_path());
        if (! $real || ! is_dir($real) || ! is_writable($real) || is_link($directory)
            || $real === $project || str_starts_with($real, $project.DIRECTORY_SEPARATOR)
            || (fileperms($real) & 0077) !== 0) {
            throw new DomainException('Evidenzordner muss existieren, privat (0700), schreibbar und ausserhalb des Projekts/Webroots sein.');
        }

        return $real;
    }

    public function baseline(string $directory, StagingInventory $inventory): array
    {
        $file = $directory.'/upgrade-before.json';
        if (is_link($file)) {
            throw new DomainException('Inventar darf kein Symlink sein.');
        }
        if (file_exists($file)) {
            if (! is_file($file) || filesize($file) > 20 * 1024 * 1024) {
                throw new DomainException('Vorhandenes Inventar ist ungültig.');
            }
            $before = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($before) || $inventory->capture($before) !== $before) {
                throw new DomainException('Bestand weicht vom gespeicherten Ausgangsinventar ab. Keine weitere Änderung.');
            }

            return $before;
        }
        $before = $inventory->capture();
        $json = json_encode($before, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
        $mask = umask(0077);
        try {
            $handle = @fopen($file, 'x');
        } finally {
            umask($mask);
        }
        if ($handle === false) {
            throw new DomainException('Ausgangsinventar konnte nicht exklusiv angelegt werden.');
        }
        try {
            if (fwrite($handle, $json) !== strlen($json) || ! fflush($handle)) {
                throw new DomainException('Ausgangsinventar nicht vollständig gespeichert. Keine Migration ausgeführt.');
            }
        } finally {
            fclose($handle);
        }

        return $before;
    }
}
