# TripControl

TripControl verwaltet Reisen, Buchungen, Zahlungen, Aufgaben, Dokumente und geteilte Reiseübersichten. Die Anwendung läuft mit Laravel 13 und Blade auf PHP 8.3 und MySQL. Auf Metanet wurden zuletzt PHP 8.3.36 für Web/FPM und 8.3.21 für SSH/CLI beobachtet. Technische Mindestversion ist PHP 8.3.21; PHP 8.4 ist nicht erforderlich.

Composer löst Abhängigkeiten mit `config.platform.php=8.3.21` auf. Ein erfolgreicher Kompatibilitätstest bescheinigt keine aktuellen Sicherheitskorrekturen des PHP-Binaries: Web, SSH und Cron sollen einen vom Hoster gepflegten PHP-8.3-Patchstand verwenden. `php -v` und `php -m` für den konkreten SSH-/Cron-Pfad separat von der Web-phpinfo prüfen. Es ist kein Wechsel der produktiven PHP-Webversion erforderlich.

**Bestehende Produktion aktualisieren:** ausschliesslich nach [DEPLOY_METANET.md](DEPLOY_METANET.md) vorgehen. Keine Neuinstallation über vorhandene Daten ausführen. [Umsetzungsstand und Prüfgrenzen](SECURITY_IMPLEMENTATION.md).

## Neue lokale Entwicklungsinstallation

Nur in einem neuen, getrennten Verzeichnis mit eigener Datenbank:

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve
```

Die leere SQLite-Datei dient ausschliesslich der lokalen Entwicklung; alternativ eine eigene MySQL-Entwicklungsdatenbank konfigurieren. Für optionale lokale Beispieldaten `php artisan db:seed` verwenden. Der Demo-Seeder ist ausserhalb von `local`/`testing` gesperrt und darf niemals produktive Konten erzeugen. Die Demo-Konten verwenden ausschliesslich lokal `password`.

Dokumente liegen privat. Ein `storage:link` ist dafür nicht erforderlich. Vorhandene Fallback-Pfade werden beim Lesen weiterhin berücksichtigt.

## Tests und Assets

Die Staging-Abnahme wurde vom Betreiber am 24.10.2026 bestätigt. Für das bestehende Produktivsystem ist das [kontrollierte Upgrade-Skript](UPGRADE_METANET.md) vorbereitet: `php ops/metanet/upgrade.php` prüft standardmässig nur; Änderungen benötigen ausdrücklich `--apply` und die dokumentierten Schutzbedingungen.

Die [Metanet-Staging-Abnahme](STAGING_ABNAHME_METANET.md) enthält die vorbereitete Backup-/Restore-Probe, die SMTP-/IMAP-Abnahme und die Konfigurationsvorlage für `travel-at.aufbollen.ch`. `staging:inventory` und `staging:mail-check` laufen nur bei expliziter Freigabe in `APP_ENV=staging`; Staging-Mails dürfen ausschliesslich an `STAGING_MAIL_RECIPIENT` gehen. Auf Produktion bleiben die Staging-Kommandos gesperrt.

```bash
composer test
pnpm install --frozen-lockfile --ignore-scripts
pnpm run build
```

Die Tests verwenden standardmässig SQLite im Speicher und gefälschte HTTP-/Storage-Dienste. Es werden weder echte OpenAI-Aufrufe noch echte Mails gesendet. Für den separaten MySQL-Testlauf siehe Deploymentanleitung. Die Suite zerstört ihre Testdatenbank; sie verweigert Datenbanknamen ausser `:memory:` oder einem Namen mit `_test` am Ende und verweigert einen anderen Anwendungsmodus als `testing`.

Die CI-Matrix in `.github/workflows/tests.yml` prüft PHP **8.3.21 und 8.3.36**, jeweils mit MySQL 8.0 und SQLite, inklusive der tatsächlichen Composer-Plattformanforderungen. `ops/ci/build-php.sh` baut dafür die offiziellen PHP-Quellen mit festen SHA-256-Prüfsummen; eine abweichende Laufzeitversion oder fehlende Erweiterungen lassen den Job vor den Tests abbrechen. Die CI-Builds enthalten auch IMAP und mbregex, ohne echte Mailserver anzusprechen. Der [Oktober-Nachweis](outputs/release-upgrade-2026-10-24/README.md) mit 64 Tests / 459 Assertions dokumentiert den damaligen Release. Die MySQL-Sperr-/Upgrade-Prüfungen werden unter SQLite übersprungen. Der optionale Restore-Test benötigt zusätzlich MySQL-Clientwerkzeuge und eine separate leere Testdatenbank. Die gebauten Assets werden mit ausgeliefert; auf Metanet ist kein Node-Prozess nötig. Tailwind wird lokal gebaut, JavaScript von der eigenen Domain geladen.

**Lokaler Nachweis vom 21.11.2026:** Jeweils PHP **8.3.21 und 8.3.36** mit MySQL **8.0.46**: **78 Tests / 476 Assertions, keine übersprungenen Tests**, einschliesslich echter Dump-/Datei-Restore-Probe und wiederholtem Bestandsupgrade. Mit SQLite jeweils **78 Tests / 410 Assertions, zehn MySQL-Prüfungen übersprungen**. Composer-Plattformprüfung und PHP-Syntaxprüfung bestanden auf beiden Laufzeiten; Composer-Audit ohne bekannte Advisories. Isolierte macOS/ARM64-Builds aus offiziellen PHP-Quellen; keine Metanet-, SMTP-/IMAP- oder OpenAI-Verbindungen. IMAP und mbregex sind in diesen lokalen Builds nicht enthalten; Mailbox/HTTP werden in der Suite durch Testimplementierungen ersetzt. Zusätzlich ist der erfolgreiche GitHub-CI-Lauf für den jeweiligen Release-Commit erforderlich.

## Architektur

An LEG orientiert: kleine Controller, FormRequests, Policies, fachliche Dienste, lokale Assets und Cron statt dauerhaft laufender Worker. Bestehende Konten behalten ihre bcrypt-Passwörter und bisherige Reisefreigaben ihre Bearbeitungsrechte. Neue Kontofreigaben bieten «Kann lesen» und «Kann bearbeiten». Beim öffentlichen Countdown bestimmt die bestätigte Empfängervorschau, welche Reisen und Geburtstage sichtbar sind.

- `DocumentStorage` bündelt private Uploads, Prüfsummen, Transaktionskompensation, alte Lesepfade und vorgemerkte Bereinigung.
- `BookingData` vereinheitlicht Validierung und Normalisierung manueller und importierter Buchungen.
- `Trip::visibleTo()` bündelt die Sichtbarkeit eigener und geteilter Reisen.
- `EmailIdentity` serialisiert Registrierungen und Alias-Erstellung über beide Tabellen.
- `IncomingMailImporter` orchestriert `ImapMailbox`, `TrustedMailSender`, `MailContentReader` und `MailPdfRenderer`. Alle Aufrufwege teilen eine Prozesssperre.
- `UsesOpenAi` und `AiBudget` bündeln API-Verhalten und Verbrauchslimits. Sicherheitsheader und minimierte Aktionslogs liegen in Middleware.

## Reise- und Tagesplanung

Unter **Reise → Tagesplan → Reise planen** können Eigentümer und Bearbeitende einen persönlichen Entwurf für die Reise erstellen. Für einen einzelnen Tag öffnest du den Tag und wählst **Tag planen** oder **Restaurant finden**. Im Planer kannst du auch einen Vorschlag für einen Flug, eine Fahrt, eine Unterkunft oder eine Aktivität anfordern.

Einen vorgeschlagenen Transfer fügst du mit **Fahrt hinzufügen** direkt dem Tag hinzu. Über **Anpassen** kannst du vorher Orte oder Abfahrt ändern. Für eine eigene Fahrt wählst du am gewünschten Tag **Fahrt hinzufügen** bzw. **Eigene Fahrt hinzufügen**, gibst Start und Ziel ein und wählst **Fahrt speichern**. Fehlen einer gespeicherten Fahrt Kilometer oder Fahrzeit, kannst du den fehlenden Wert direkt beim Eintrag berechnen lassen.

Findet die Ortssuche mehrere passende Adressen, wählst du den Kartenpunkt direkt unter Start oder Ziel und speicherst die Fahrt. Am Check-out-Tag kann der Tagesplan die Fahrt vom Hotel der Vornacht zum Abflughafen vorschlagen, wenn Unterkunft und Abflugsegment eindeutig sind.

Bei **Restaurant finden** gibst du einen Suchort an oder setzt mit **Beim Hotel** den Ort einer Unterkunft an diesem Tag ein. **Restaurants im Web suchen** startet die Recherche für diesen Ort und das Thema. **Mit Reisedaten planen** startet die Planung ohne neue Websuche. Quellen stehen bei den jeweiligen Vorschlägen.

Rückfragen beantwortest du direkt beim Entwurf. Dort kannst du auch einen Vorschlag präzisieren. Beim Senden erhält OpenAI das angegebene Reiseziel, den Reisetyp, den Zeitraum, das Thema, deine Wünsche und den bisherigen Austausch zu diesem Entwurf sowie die aktiven Buchungen und Tagesplaneinträge mit Art, Titel, Status, Orten und Ortszeiten. Jede Antwort startet eine eigene Sitzung. Gespeicherte Notizen, Buchungsreferenzen, Zahlungsfelder und Belege bleiben in TripControl. **Neuer Wunsch** öffnet eine neue Anfrage. **Letzten Entwurf öffnen** führt zurück zum zuletzt erfolgreich erstellten Entwurf.

Der Agent prüft erste Ideen mit dem lokalen Werkzeug `check_plan`. TripControl gleicht auch den fertigen Entwurf mit den Fixpunkten ab. Erst deine Einzelbestätigung fügt einen datierten Vorschlag als bearbeitbaren, ungebuchten Eintrag hinzu. Wenn jemand zwischenzeitlich einen Fixpunkt bearbeitet, fordert TripControl einen neuen Entwurf an.

Bei einem Fahrvorschlag mit berechneter Route übernimmst du Start, Ziel und Fahrdaten mit **Fahrt übernehmen**. Fehlen die Werte, kannst du die Adressen präzisieren oder **Fahrt ohne Distanz und Fahrzeit übernehmen** wählen. Für die Berechnung hinterlegt der Betreiber `OPENROUTESERVICE_API_KEY` in der bestehenden `.env` und führt auf Metanet `/opt/php83/bin/php artisan config:clear` aus. Der Dienst erhält Start und Ziel und liefert Strassenkilometer und geschätzte Fahrzeit ohne Live-Verkehr. [openrouteservice](https://openrouteservice.org/)

Der Planer nutzt den vorhandenen `OPENAI_API_KEY`. Das Modell ist mit `OPENAI_PLANNER_MODEL` konfigurierbar und auf `gpt-6.2-sol` voreingestellt. Der API-Schlüssel braucht `api.agents.read`, `api.agents.write` und `api.responses.write`. Der Koordinator beauftragt die für den Auftrag passenden Fachagenten innerhalb einer OpenAI-Sitzung. Sitzung und optionale öffentliche Recherche zählen jeweils einmal für `AI_DAILY_LIMIT`. Die Recherche verwendet separat die Responses API mit `store: false`. [Agents API](https://developers.openai.com/api/docs/guides/agents-api/quickstart) · [Fachagenten](https://developers.openai.com/api/docs/guides/agents-api/multi-agent)

TripControl veranlasst die Sitzungslöschung unmittelbar nach Erfolg oder Fehler. Für Wiederholungen wird nur die Sitzungs-ID mit Fälligkeitszeit gespeichert. Beim Update die Migrationen ausführen. Der Laravel-Scheduler startet `planner:cleanup` alle fünf Minuten. Auf Metanet ohne aktiven Laravel-Scheduler in Plesk alle fünf Minuten `/opt/php83/bin/php /home/httpd/vhosts/aufbollen.ch/travel.git/artisan planner:cleanup` im SSH-Pfadkontext ausführen. Bei einer chroot-basierten Aufgabe den Projektpfad `/travel.git/artisan` verwenden. Auch nach einem unterbrochenen PHP-Prozess wird die Sitzung nach Ablauf der 15-minütigen Schutzfrist zur Löschung fällig. [Sitzungen verwalten](https://developers.openai.com/api/docs/guides/agents-api/sessions/manage)

## AI- und Mailimport

Ein gesetzter `OPENAI_API_KEY` aktiviert die Belegerkennung. Auf der Reiseseite lassen sich bis zu drei Dateien à 10 MiB zur Prüfung einlesen. «Manuell erfassen» und «Nur als Dokument ablegen» stehen unabhängig davon zur Verfügung. Webbelege und angenommene Weiterleitungen erscheinen im persönlichen Belegeingang. Bei direkt erfassten Buchungen führt «Zur Buchung» in die Reise. Bei offenen Entwürfen lassen sich Original, Buchungsdaten und Anzahlung prüfen und mit «Beleg übernehmen» speichern.

Neue AI- und Mailimporte lesen Flugteilstrecken im gleichen Auswertungsschritt mit aus. Wer die vorgeschlagenen Strecken bei «Beleg übernehmen» bestätigt, übernimmt Hinflug, Rückflug und Umstiege mit lokalen Abflug-/Ankunftsdaten, Uhrzeiten und IANA-Zeitzonen in den Tagesplan. Bei bestehenden Flugbuchungen unter **Buchung bearbeiten → Flugstrecken im Tagesplan** oder **Ohne Tageszuordnung** die Aktion **Flugstrecken aus Dokumenten lesen** verwenden. Als Grundlage dienen die bei dieser Buchung hinterlegten PDFs oder Bilder.

Die Tabelle `booking_flight_extractions` speichert den Dateiinhalt-Hash und das Auswertungsergebnis dauerhaft pro Buchung. Erfolgreiche Auswertungen, leere Ergebnisse und Angaben mit manuellem Prüfbedarf werden bei späteren Klicks wiederverwendet. Manuell bearbeitete oder entfernte Teilstrecken bleiben bei erneuter Prüfung derselben Unterlagen erhalten. Neue Dateiinhhalte können eine neue Auswertung auslösen. Fehlgeschlagene API-Aufrufe benötigen eine gezielte Wiederholung über die entsprechende Aktion. Gespeicherte Antworten lassen sich nach einer Unterbrechung ohne weiteren OpenAI-Aufruf übernehmen. Eine offene Auswertung mit ungewissem Ergebnis bleibt zur manuellen Klärung gespeichert.

Für die Zuordnung muss die Von-Adresse der Weiterleitung eindeutig zu einem Reisekonto ohne Administratorrechte gehören. Die Hauptadresse oder der verwendete Alias muss bestätigt sein. Benutzer fordern die Bestätigungsmail unter **Einstellungen → E-Mail-Adressen** an. Die SMTP-Daten stehen in `.env`. Bestehende Benutzer können sich auch ohne Bestätigung weiterhin anmelden.

Auch **Als Anhang weiterleiten** wird für eingebettete Originalmails (`message/rfc822`) unterstützt. Der Belegeingang übernimmt den lesbaren Buchungstext sowie unterstützte PDF-, JPEG-, PNG- und WebP-Belege aus der Weiterleitung.

Der Mailimport sendet Betreff, bis zu 12’000 Zeichen Mailtext und die unterstützten PDF- und Bildbelege gemeinsam an die OpenAI Responses API. PDFs werden direkt als Dateidaten übergeben. TripControl fordert strukturierte Buchungsdaten mit `store=false` an. Das Modell ist über `OPENAI_BOOKING_MODEL` wählbar. [Dateieingaben](https://developers.openai.com/api/docs/guides/file-inputs) · [Strukturierte Ausgaben](https://developers.openai.com/api/docs/guides/structured-outputs)

Bei einer vollständigen Buchung vergleicht TripControl den erkannten Buchungszeitraum mit den Reisen des Absenders, einschliesslich Freigaben. Überlappt genau eine Reise und deckt sie den gesamten Zeitraum ab, erfasst TripControl die Buchung mit Originalbeleg direkt, sofern der Absender die Reise bearbeiten darf. Ohne Überschneidung legt TripControl für diesen Zeitraum eine eigene Reise an. Bei unklaren Daten, teilweisen oder mehrfachen Überschneidungen, fehlenden Schreibrechten oder einem möglichen Buchungsduplikat bleibt der Beleg zur Prüfung im Eingang. Reine Reisedokumente prüft der Absender ebenfalls dort. Bei direkt erfassten Flügen stehen die gelesenen Strecken für die spätere Übernahme in den Tagesplan bereit.

Fehlt im Entwurf ein Beleg, sucht TripControl anhand seiner gespeicherten SHA-256-Prüfsumme in den konfigurierten Ablagen. Über **Originaldatei erneut auswählen** kannst du dieselbe Datei beim Speichern wieder hinzufügen. Fehlt bei einer Weiterleitung das einzelne PDF «Weitergeleitete E-Mail.pdf», kannst du auch den gespeicherten Mailtext lesen und ihn ausdrücklich als PDF-Ersatzbeleg übernehmen. In der Reise erscheint er als «Kopie des weitergeleiteten Mailtexts.pdf».

`MAIL_IMPORT_ENABLED=true` aktiviert den Mailimport. Standardmässig prüft `MAIL_IMPORT_AUTH_MODE=authserv` das DMARC-Ergebnis des bestätigten Empfangsservers. Alternativ prüft `dkim` die Weiterleitung anhand ihrer DKIM-Signatur. Dafür die Importadresse beim Weiterleiten ins **An** oder **Cc** setzen. TripControl prüft den öffentlichen DNS-Schlüssel der Absenderdomain, den signierten Empfänger, den vorhandenen Betreff und den vollständigen Nachrichteninhalt.

Mit `MAIL_IMPORT_AUTH_MODE=verified_sender` genügt die bestätigte Von-Adresse der äusseren Nachricht. Das funktioniert ohne DKIM und ohne Freigabe eines Empfangsservers. Die Von-Adresse lässt sich fälschen. Auch eine solche Nachricht kann das KI-Tageskontingent des zugeordneten Kontos beanspruchen und automatisch Reisen, Buchungen und Dokumente anlegen. Bei einer geteilten Reise werden direkt erfasste Belege für deren berechtigte Teilnehmer sichtbar. [Betriebsmodus wählen und aktivieren](DEPLOY_METANET.md#7-mailimport-separat-freigeben)

```bash
php artisan mail:import --limit=1
php artisan mail:retry ID
```

Fehlerhafte Mails bleiben ungelesen. Nach der Fehlerkorrektur kann ein Administrator sie unter **E-Mail-Import → Erneut freigeben** für einen weiteren Abruf vormerken. Bei erreichtem KI-Tageslimit läuft die Prüfung ab dem nächsten Kalendertag automatisch weiter.

TripControl erkennt bekannte Postfach-UIDs. Für neue Importe mit eindeutiger Message-ID erkennt es auch eine erneute Zustellung unter anderer UID anhand von Konto, Absender, Betreff, Mailtext und Anhängen. Eine geänderte Bestätigung mit derselben Message-ID durchläuft erneut den Import. Für frühere Importe gelten die bereits gespeicherten UIDs und historischen Message-ID-Einträge. Neue Mail-PDFs stellen den Mailinhalt als Text dar.

## Betrieb

```bash
php artisan deployment:check --probe-storage
php artisan documents:migrate-private
php artisan documents:migrate-private --apply
php artisan documents:cleanup --limit=100
```

Die Dokumentmigration inventarisiert standardmässig; `--apply` kopiert nach Prüfsummenprüfung. **Sie löscht keine Quellen.** Öffentlich erreichbare Legacy-Dokumente müssen zusätzlich im Webserver gesperrt werden. Die Bereinigung löscht nur ausdrücklich vorgemerkte, nicht mehr referenzierte Dateien.

`FILESYSTEM_LOCAL_ROOT` bezeichnet die einzige Schreibablage. Private/public Fallback-Wurzeln dürfen als kommaseparierte Listen zum Lesen erhalten bleiben. Web und CLI müssen dieselbe echte private Ablage und denselben `PROCESS_LOCK_PATH` erreichen. Funktionierende Produktionspfade nicht durch Beispielpfade ersetzen.

`php artisan admin:create EMAIL` erstellt ausschliesslich ein neues Administratorkonto. `php artisan account:password EMAIL` ändert nach verdeckter Passwortabfrage ein bestehendes Konto ohne Datenverlust und widerruft dessen Datenbank-Sessions.

## Währungskurse

Die festen CHF-Umrechnungskurse liegen in `config/exchange.php`. Servereigene Anpassungen bleiben in der nicht versionierten Datei `config/exchange.local.php`; bei einer neuen lokalen Installation kann `config/exchange.local.example.php` als Vorlage dienen. `EUR => 0.9150` bedeutet `1 EUR = 0.9150 CHF`. Nach Änderungen auf Metanet gezielt `php artisan config:clear` mit dem PHP der Installation ausführen. Der [Metanet-Cache-Ablauf](DEPLOY_METANET.md#6-webfreigabe-und-smoke-test) berücksichtigt die unterschiedlichen SSH- und Webpfade.
