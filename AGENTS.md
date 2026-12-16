# SprechstundenManager — verbindliche Projektvorgaben

## Produkt und Betrieb
- Produktname SprechstundenManager, Repository deckewandboden/sprechstunden-manager.
- Ziel: eigenständig installierbare, modular konfigurierbare Plattform für netstyle, andere Unternehmen und Vereine (u.a. Care and Coaching Club).
- Eine Installation mit eigener Datenbank pro Organisation; gemeinsame Codebasis. Keine kundenspezifischen Forks oder hardcodierten netstyle-Kontaktdaten.
- Erste Webspace-Installation bei IONOS, später frische Installation auf regulärem Hetzner-Webspace. PHP 8.x, PDO MySQL, MariaDB/MySQL, SMTP, Cron. Konkrete PHP-Versionen/Erweiterungen und Limits vor Freigabe am Tarif prüfen.
- Kein Docker, kein Python- oder Node-Dienst als Laufzeitvoraussetzung. Lokale Entwicklungs-/Testtools sind zulässig.
- Keine Zugangsdaten, personenbezogenen Produktivdaten, Sicherungen oder Secrets in Git. Konfiguration/Logs/nicht öffentliche Uploads außerhalb des Webroots.
- Installer mit individueller Einrichtung, DB-Prüfung, Migrationen, Erstadmin und Organisationsprofil. Installer nach Abschluss sperren. Keine voreingestellten Zugangsdaten oder aktive Beispieljobs.
- IONOS zunächst Staging mit Testdaten. Kein Versand an echte Empfänger oder Graph-Schreibzugriff bis zur Freigabe. Hetzner-Neuinstallation getrennt. Keine automatische Produktivbereitstellung aus einem Commit.

## Architektur
- PHP-Backend mit serverseitigen punktuellen Operationen, relationaler Datenbank, Fremdschlüsseln, IDs und Transaktionen. Kein clientseitiges Gesamtzustands-Update als produktive API.
- Kern: Installation, Benutzer, Rollen/Rechte, Organisation, Branding, Audit, Konfiguration, Update. Optionale Module: Sprechstunden, Einzelberatung, Fragen, Kontakte, Erinnerungen, Kalender, externe Integrationen, Auswertungen.
- Modulstatus steuert Navigation, API, öffentliche Formulare und Hintergrundjobs. Abhängigkeiten geprüft; vorhandene Daten bleiben beim Deaktivieren erhalten.
- Organisation und Partnerberater mit freigegebenen öffentlichen Profilfeldern, getrennten Login-/Kontaktadressen und getrenntem internem Profilbild/öffentlichem Avatar.
- Server erzwingt Rechte, CSRF, Passwort-Hashes, Sessions, Sperrungen und Eigentumsprüfung. Admin sieht fremde private Outlook-Termine nur als belegte Zeit; Berater sieht nur eigene/freigegebene Vorgänge.
- Einheitliche serverseitige Kalenderlogik für Arbeitszeiten, Pausen, Abwesenheit, Feiertage, Vertretung, Buchung, aktuelle externe Belegung und Zeitzonen. Transaktionale Kollisionsprüfung, auch bei parallelen Anfragen. Keine vorgetäuschte Liveverfügbarkeit.
- Microsoft Graph und SMTP als separate Adapter. Schreibzugriff, Outlook-Einladungen, Teams-Link, Reminder-Warteschlange und Wiederholungen erst nach Live-Abnahme. Jobs mit Deduplizierung, Testmodus, Fehlermeldung. Newsletter-Einwilligung separat.
- Änderungsprotokoll nach unveränderlichen IDs. Abhängige Datensätze vor Löschen prüfen, Transfer/Archivierung anbieten. Keine Secrets in Historie.

## Design und Bedienung
- Technikportal-Designmaster 2026-11-12 als verbindliche visuelle Grundlage, inklusive Originalkomponenten, Theme, Sidebar, Topbar, Rollenmenüs, hellem/dunklem/Systemmodus und Dichte.
- Logo, Farben, Name, Rechtslinks und Inhalte konfigurierbar; neutrale Installation. Landingpages pro Sprechstundentyp, Module sortierbar, Entwurf getrennt von Veröffentlichung, zugeordnete Beratungsthemen und aktueller Berater. Keine Anmeldedaten/privaten Fotos öffentlich.
- Alle Tabellen sortierbar, sichtbare auf/ab-Pfeile, Suche und sinnvolle Filter, volle Zeilenbreite. Löschen mit rotem Hover und expliziter Bestätigung, Speichern grün, Abbrechen rot. Keine generischen ungestalteten Auswahlfelder.
- Organisation/Stammdaten als aufklappbare Navigation mit Stammdaten, Rollen, Arbeitszeit, Abwesenheit, Feiertagen, Themen, Typen, Branding, Änderungsprotokoll und Integrationen.
- Tastatur, Kontrast, lange/leere Inhalte, 320/390/768/1366/1920 px, 200 % Zoom, verschiedene Rollen und Themes prüfen.

## Arbeitsweise
- Ausgangspunkt: R07.1 als Referenz, kein produktiver Server. Audit in docs/AUDIT_R07_1.md.
- Jede Änderung: Syntaxprüfung, gezielte Tests, komplette Regression, Zweitprüfung; tatsächliche Tests/Blocker mit PASS/FAIL/BLOCKED dokumentieren. Keine Demo-Funktionen als Live-Integration ausweisen.
- Entwicklungsbranch für Arbeitspakete; main bleibt versionierte Referenz. Freigabestand per Commit und Release dokumentieren. Staging vor Produktion.
- ZIP-Installations-/Updatepakete mit Windows-PowerShell-5.1-kompatiblen Skripten soweit sinnvoll und Schritt-für-Schritt-Anleitung. Backup, Migration, Wiederherstellung und Abhängigkeiten testen. Kein destruktiver Produktiveingriff ohne Freigabe.
