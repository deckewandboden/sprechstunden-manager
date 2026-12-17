# R08 – Umsetzung und Abnahme

Status am 16.12.2026: Repository eingerichtet, Architektur festgelegt. PHP-Implementierung, Hosting-Abnahme und Integrationen noch offen. Die ursprüngliche R07.1 enthält keine produktive PHP-Version.

## Aktuelle Priorisierung – 17.12.2026 (verbindliche Produktentscheidung)

**Erstes Einsatzziel: offene Sprechstunde** wie ursprünglich für netstyle geplant, nicht der gleichzeitige Ausbau aller Terminbuchungs-, Gruppen- und CRM-Funktionen. Die [60 Entwicklungsaufgaben des Produktaudits](AUDIT_R08_35_PRODUKTREIFE.md) bleiben als Backlog erhalten; ihre Priorisierung bezieht sich auf den späteren vollständigen Produktumfang. Für die erste Einsatzvariante gilt die folgende fokussierte Reihenfolge. Modulabhängige Produktionsfreigaben bleiben bestehen.

### R08.35 Theme – vorhandener Umfang, keine Neuerfindung

Der Theme-Designer ist implementiert und im CI-Lauf 49990163956 geprüft: 26 validierte Designparameter inklusive Farben, unabhängigem Hell-/Dunkel-Design, Typografie, Header/Footer, Karten-/Buttonradien, Breite, WOFF2-Schriften, individuellen Landingpage-Entwürfen, Designvorlagen und Live-Vorschau. Logos und Organisationsname sind pro separater Installation konfigurierbar; die individuelle Landingpage kann deren Darstellung ändern. Globale Themeänderungen wirken aktuell sofort, individuelle Entwürfe erst bei Veröffentlichung. Die Vorschau im Designer ist schematisch; die gespeicherte Entwurfsseite zeigt den tatsächlichen Inhalt. Der [R08.35-Stand](R08.35_PORTAL.md) ist die Grundlage für die erste offene Sprechstunde. Eigene Untermarken/Logos je Landingpage, Hero-/Medienblöcke, erweiterter Inhaltsbaukasten, Terminologie und E-Mail-Designs bleiben Erweiterungen im Backlog, nicht fehlende Grundfunktionen des Themes. Jeder neue öffentliche Block muss das bestehende Theme vollständig verwenden.

### Erstes zusammenhängendes Funktionspaket: offene Sprechstunde (20 Punkte)

1. Offene Sprechstunde als eigener konfigurierbarer Angebotsmodus; bestehende Einzelberatungen unverändert, additive Migration.
2. Keine Pflichtbuchung und kein Pflichtkonto für spontane Teilnahme; Teilnehmerzahl nicht aus Einzelbuchungen ableiten.
3. Konfigurierbare wiederkehrende offene Termine mit lokaler Zeitzone, beispielsweise Montag 11–12 Uhr bei netstyle – keine hardcodierten Kundentermine.
4. Einmalige Termine zusätzlich zur Serie.
5. Einzelne Termine ausnehmen, verschieben und absagen; nächste gültige Sitzung korrekt anzeigen.
6. Bearbeitbare Serien und zukünftige Planung, historische Daten unverändert erhalten.
7. Ort/Format der Sprechstunde (online, vor Ort oder hybrid).
8. Alternativ ein manuell gepflegter HTTPS-Meeting-Link für Teams; automatische Graph-Termin-/Teams-Erstellung nicht voraussetzen.
9. Veröffentlichungssteuerung für den Beitrittslink mit klarer Anzeige-/Zeitregel; private oder nicht veröffentlichte Angebote nicht öffentlich ausgeben.
10. Öffentliche Landingpage: Datum, Uhrzeit, Thema, Beschreibung, zuständiges Team und nächste Veranstaltung, leere-/abgesagte Zustände.
11. Anzeige „Jetzt teilnehmen“ während des definierten Teilnahmefensters (keine Behauptung tatsächlicher Meetingaktivität); vor dem Termin klare Ankündigung.
12. Freiwillige, unabhängige Ankündigungs-/Erinnerungsanmeldung; kein Pflichtformular vor Teilnahme.
13. Double-opt-in, Widerruf sowie Versandstatus; tatsächlicher Versand erst nach freigegebener SMTP-Anbindung, keine falschen Bestätigungen.
14. Bestehendes Frageformular als optionales separates Modul mit Berechtigungsprüfung.
15. Administrationsansicht für offene Termine, Serien, Status und Vorschau.
16. Öffentliche Anzeige im vorhandenen individuellen Theme einschließlich Organisation/Logo, Farben, Schrift, Header/Footer, Desktop/Mobil.
17. Entwurf, Vorschau, Veröffentlichung, Rücknahme und getrennte Installationen überprüfen; keine Änderungen an bereits veröffentlichten individuellen Designs ohne Freigabe.
18. Keine persönliche Registrierung oder analytische Erfassung erzwingen; freiwillige personenbezogene Funktionen separat datenschutz- und sicherheitsseitig absichern.
19. Syntax, gezielte Funktions-/Negativtests, volle Regression sowie echte Chromium-Prüfung (320/390/768/1366/1920 px, 200 % Zoom, Hell/Dunkel/System, netstyle und neutrale Vereinskonfiguration).
20. Staging-Paket, Installation auf IONOS, Host-/HTTPS-/Cron-/Restore-Abnahme und anschließend erst ausdrücklich freigegebener Livebetrieb; keine externen Schreibzugriffe oder echten Nachrichten ohne Freigabe.

Gruppenplatzbuchung, Warteliste, Teilnehmer-Self-Service, erweiterte Kontaktakte, Zahlung, zusätzliche Kalenderprovider und weitere CMS-/Theme-Erweiterungen werden später in gesonderten Paketen umgesetzt. Kein unnötiger Umbau des Einzelterminschemas vor der offenen Sprechstunde. Der bestehende White-Label-Ansatz (eigene Installation/DB je Organisation, gemeinsame Codebasis) bleibt verbindlich.

## Ursprüngliche übergreifende Reihenfolge (Bestandsplanung)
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
