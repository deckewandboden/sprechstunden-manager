# R08 – Umsetzung und Abnahme

Status am 16.12.2026: Repository eingerichtet, Architektur festgelegt. PHP-Implementierung, Hosting-Abnahme und Integrationen noch offen. Die ursprüngliche R07.1 enthält keine produktive PHP-Version.

## Reihenfolge
1. PHP/MariaDB-kompatiblen Grundaufbau und Abhängigkeiten definieren, Webroot/privaten Speicher trennen, portable URLs. CI mit PHP-Syntaxprüfung, Unit-Tests, SQL-Migration und MariaDB-Dienst (isolierte Testdaten).
2. Schema, Migrationen, Installer/Update, Rechte/Authentifizierung, Passwortverwaltung und Audit. Test: leere DB, erneuter Installationsaufruf, Rollen/CSRF, verbotene Direktaufrufe und Wiederherstellung.
3. Portal-Master-Design, Organisation und Profile/Avatar, Branding, Stammdaten, Modulschalter. Test einer netstyle- und einer Vereinsinstallation, keine Fremdmarken oder fremden Daten.
4. Sprechstundentypen, Serien und Ausnahmen, Kalender, Arbeitszeiten, Abwesenheit, Vertretung, Themen und Einzelberatung. Test konkurrierender Buchungen, Zeitzonen, Überlappungen, Berechtigungen.
5. Veröffentlichbare Landingpage-Module, Frageformular in zwei Schritten, Kontakte/Dubletten, CSV, Erinnerungen/Einwilligungen. Test deaktivierter Module auch über direkte Requests. Rechtstexte je Installation.
6. Microsoft Graph (Verbindungen pro Tenant, Mailboxzuordnung, lesend dann Schreibzugriff), Outlook-/Teams-Termine und SMTP/Cron mit Jobstatus und Deduplizierung. Live-Abnahme nur mit Testkonten und Freigaben.
7. Design-/Browserabnahme aller Rollen, Formulare und Ansichten, mobile/desktop, Hell/Dunkel/System, inklusive alter Befunde. Vollständige Regression.
8. Versioniertes IONOS-Staging-Paket, Installation, Backup/Restore, Versand-Testmodus, Freigabe. Anschließend später identisches Release auf Hetzner frisch installieren; Konfigurationsimport optional ohne Besucher-, Test- oder Zugangsdaten.

## Freigabekriterien
- Kein PASS für nicht durchgeführte Tests. Details, Testdaten, Commit, Version und Prüfprotokoll festhalten.
- Sichere individuelle Installer-Einrichtung; kein öffentliches Standardpasswort, keine Zugangsdaten in Git.
- Keine doppelten Buchungen oder Einladungen und keine Anzeige fremder privater Kalenderdaten.
- Keine inkonsistenten verwaisten Datensätze nach Änderungen/Löschungen/Deaktivierungen.
- Separate Abnahme der produktiven PHP-/Datenbankversion, Browser, Microsoft-Tenant und Versand.
- Vor der ersten Webspace-Installation: IONOS-Tarif, tatsächliche PHP-Version, PDO/cURL usw., Datenbank, Cron, SMTP, Upload-Limits und HTTPS im Ziel prüfen. Nicht von VPS oder Docker ausgehen.
