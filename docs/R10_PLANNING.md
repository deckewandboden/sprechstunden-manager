# R10 Alpha 1 – Terminplanung und Kalender

**Entwicklungsstand, keine Produktionsfreigabe.** R10 baut auf R09 (Microsoft Graph) auf. Eine eigene Datenbank je Installation, PHP >= 8.2 und MariaDB/MySQL. Keine zusätzlichen Laufzeitdienste. Das Original-Theme und die Rollen-/CSRF-Mechanik bleiben bestehen.

## Funktionen

- Organisation & Stammdaten > Arbeitszeiten: organisationsweiter Wochenplan einschließlich Pausen. Neue Berater erben ihn. Bestehende individuelle Profile bleiben unverändert. Ein Berater kann ein eigenes Profil führen und wieder auf das Organisationsprofil wechseln. Wechsel und Änderungen werden gegen alle betroffenen zukünftigen Termine geprüft. Kein Standard-Arbeitszeitmodell wird ungefragt aktiviert.
- Organisation & Stammdaten > Feiertage & Ferien: Bundesland auswählen, jährlich wiederkehrende landesweite Feiertage berechnen und ausdrücklich importieren. Die Berechnung verwendet die geltenden wiederkehrenden Regeln als Ausgangspunkt für 2026–2035. Vor Anwendung jedes Jahres die Regeln abgleichen; kommunale (u. a. Augsburg, Teile Bayerns, Sachsens und Thüringens) und einmalige Sonderfeiertage separat als Feiertag anlegen. Nicht gewählte Regionen blockieren nicht. Ohne importierte Daten gibt es keine automatische Feiertagssperre. Feiertage und Betriebsferien blockieren, Schulferien werden nur angezeigt.
- Schulferien: offizielle KMK-ICS-Datei für das ausgewählte Bundesland herunterladen und hochladen. Zulässiges Format: ganztägige VEVENTs mit DTSTART, exklusivem DTEND und SUMMARY; kein RRULE. Keine unkontrollierten externen Downloads. Wiederholte identische Importe erzeugen keine Duplikate; geänderte oder entfernte Ferienzeiträume manuell abgleichen. Zeiträume können direkt erfasst, geändert und gelöscht werden.
- Abwesenheit: Urlaub, Krankheit und sonstiger Zeitraum, Überlappungen werden abgelehnt. Neue Buchungen und Serien verwenden die ausdrücklich zugeordnete, verfügbare Vertretung. Keine Vertretungsketten. Berater erhalten nur die eigenen tatsächlich zugewiesenen Termine. Die öffentliche Seite zeigt bei einer Buchungsanfrage den tatsächlich ausgewählten Berater an, nicht den Abwesenheitsgrund.
- Wenn ein Admin eine Abwesenheit mit der ausdrücklichen Option „Betroffene lokale Termine … übertragen“ speichert, werden nur kollisionsfreie zukünftige lokale Termine übertragen. Sitzungen mit Teilnahmelink, zugeordneten Fragen, laufende Termine und Outlook-gebundene/unaufgelöste Beratungen bleiben geschützt. Bei einem Konflikt wird der gesamte Vorgang zurückgerollt. Lokale Beratungen gehen wieder in Status Angefragt. Beim Löschen/Ändern einer Abwesenheit werden bereits übertragene Termine bewusst nicht automatisch zurückverschoben.
- Sprechstunden > Terminserien: Admin legt wöchentlich oder alle 2/3/4 Wochen eine begrenzte Serie von bis zu einem Jahr an. Die einzelnen Termine werden sofort in einer Transaktion gespeichert, nicht erst durch einen Cronjob. Wahlweise alle Termine gültig oder Konflikttage explizit überspringen, Ergebnisliste mit Datum/Hinweis. Serien prüfen Arbeitszeiten, Pausen, Sperrtage, Vertretung, Belegung und – sofern aktiviert – Outlook; Ausfall von Graph führt zur Ablehnung. Bei Graph sind höchstens drei Berater pro Serienanlage zulässig. Keine Serien-Teams-Links, kein Versand; Einzeltermine können weiter bearbeitet und einzeln abgesagt werden. Löschen der Serienmetadaten erst nach Absage aller zukünftigen Termine; frühere Termine bleiben erhalten. Kein automatisches endloses Verlängern.
- Nächste Sprechstunde: nur tatsächlich erzeugte, geplante Termine eines aktiven Typs und Beraters; übersprungene oder abgesagte Einträge erscheinen nicht. Aktueller Berater und öffentliche Kontaktfreigaben folgen der tatsächlichen Zuordnung.
- Beratungstermine > Umbuchen: lokale bevorstehende Termine mit demselben Datensatz und gleicher Dauer verschieben bzw. (Admin) einem anderen Berater zuordnen. Lokale und aktivierte externe Belegung erneut prüfen; Status auf Angefragt setzen. **Kein** impliziter Versand. Extern synchronisierte, ausstehende oder unklare Vorgänge sind nicht umbuchbar; Outlook-Umbuchung/organisatorübergreifende Migration ist ein eigenes Folgepaket.

## Update auf IONOS-Staging

1. Keine produktive Installation oder Graph-Schreibfreigabe voraussetzen. Staging und Produktivdaten strikt trennen.
2. Wartungsfenster; Cron-Worker stoppen. Datenbank exportieren, privaten storage samt Graph-Schlüssel und aktuelle Dateien separat sichern.
3. Neue Dateien unter demselben Projektpfad übertragen. Webroot weiterhin ausschließlich public. storage/config.json und graph.key niemals ersetzen.
4. Via private CLI mit der PHP-Version der Anwendung: `php bin/migrate.php --backup-confirmed`. Schema 003 muss gemeldet werden. Migrationen 001/002/003 bei Neuinstallation. Bei Fehler nicht erneut blind starten; Sicherung prüfen, ggf. unveränderte R09-Dateien, private Daten und DB konsistent wiederherstellen.
5. Als Admin Organisationsarbeitszeiten, Bundesland/Sperrtage, Beraterprofile und geplante Serien prüfen. Testfälle aus docs und CI anhand synthetischer Daten ausführen. Echte Tenant-Verbindung, E-Mail, Graph-Schreiben sowie produktive Einladungen erst nach separater Freigabe.
6. Erst bei grüner Staging-Abnahme Cron-Worker wieder starten; keine automatische Produktivbereitstellung.

## Quellen zum manuellen Abgleich

- https://www.bundesbank.de/resource/blob/749314/d727f4a4d67d280c9d80b52c0f275e9c/472B63F073F071307366337C94F8C870/feiertage-in-deutschland-1-data.pdf
- https://www.dgb.de/service/ratgeber/feiertage/
- https://www.kmk.org/service/ferienregelung/ferienkalender.html

## Testplan

Syntax, bestehende R08/R09 Unit-, HTTP- und Graph-Regression, R10-Migration und Kalenderintegrationssuite gegen isolierte MariaDB. Der Graph-Testtransport ist synthetisch und ausschließlich für CLI-Testprozesse verfügbar. Browserabnahme (auch Mobil/Zoom/Themes) und echter Microsoft-Mandant bleiben separate Freigabepunkte. Ein echtes KMK-ICS-Exemplar muss die Staging-Abnahme zusätzlich prüfen.
