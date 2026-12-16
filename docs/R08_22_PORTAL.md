# R08.22 – Funktionsfähiger Portal-Kern (Entwicklungsstand)
 
- Einrichtung über privaten Setup-Schlüssel, Konfigurationsdatei außerhalb des Webroots, PHP-Session, CSRF, Login-Limits und Sessionwiderruf.
- PHP-Portal mit rollenabhängiger Navigation, Modulschaltern, Organisation, Branding, Rollen und Konten, Beratungstypen, Themen, Beraterprofilen, Entwurf/Veröffentlichung, Arbeitszeiten, Ausnahmen, Einzelterminen, Serien, Buchungen, Stornierungen, Fragen, Kontakten, CSV, Auswertungen und Audit.
- Einheitliche transaktionale Terminprüfung für neue Portal-Routen. Arbeitszeitfenster explizit erforderlich; keine angenommenen externen Kalenderzeiten. Serien vollständig oder gar nicht gespeichert.
- Warteschlange ausschließlich Testmodus; Graph, SMTP, Outlook und Teams noch nicht angebunden. Keine Live-Zusage; manuelle Sperrzeiten sind keine Graph-Synchronisation.
- Technikportal-Farbpalette, Sidebar/Topbar, responsive Navigation, System/Hell/Dunkel und Dichte; visuelle Gegenprüfung auf Zielgeräten ausstehend.
- Getrennte Freigabe auf realem IONOS-Webspace einschließlich HTTPS, PHP-Version, Datenbank, Cron, Backup/Restore sowie Browserabnahme erforderlich. Keine automatische Produktivbereitstellung.
 
## R08.24
- Individuelle Organisationslogos, getrennte interne Profilbilder und öffentliche Avatare, GD-gestützte Dekodierung/Neukodierung; keine ungeprüften Originaldateien im Webroot. Öffentliche Avatare nur bei freigegebenem aktivem Beraterprofil.
- Administratoren können zukünftige Termine unter Arbeitszeit- und Kollisionsprüfung auf eine Vertretung übertragen.
- R08.23: alle bisherigen PHP-Tests sowie 77 neue Portal-Checks bestanden; der HTTP-Test stoppte nach 8 Checks aufgrund des falsch kodierten Testparameters für ein PHP-Array. R08.24 korrigiert die Testübermittlung, erneute Abnahme läuft.

## R08.25
- Optionaler, standardmäßig deaktivierter Microsoft-Graph-Leseadapter für getSchedule, explizite Postfachzuordnung und fail-closed bei externen Fehlern. Keine Kalenderinhalte gespeichert, keine Live-Schreibzugriffe.
- Separater Einwilligungsprozess mit Pending-Status, gehashten zeitlich begrenzten Bestätigungstokens, Widerruf sowie Admin-Übersicht. Im Staging wird keine Bestätigung versendet; aktive öffentliche Double-opt-in-Zustellung bleibt bis zur freigegebenen SMTP-Anbindung gesperrt.
- Der HTTP-Test von R08.24 hat 28 Prüfungen erfolgreich ausgeführt; die Test-Logik zur Prüfung des deaktivierten Formulars benötigt den zuvor erhaltenen CSRF-Token. In R08.25 korrigiert.

## R08.26
- R08.25: Syntax, Altregression, 99 Portal-Prüfungen, 14 Graph-Fixtures und 30 HTTP-Prüfungen bestanden. Cron initial fehlgeschlagen: Config-Klasse nicht eingebunden; korrigiert.
- Browserautomation mit Chromium, fünf Bildschirmbreiten, Tabelleninteraktion, Themenwechsel, responsiver Navigation; echte parallele Buchungsprüfung aus zwei CLI-Prozessen, isolierter DB-Backup/Restore und wiederholbarer Migrationstest ergänzt.
- ZIP-Paketgenerator und PowerShell-5.1-Installationsvorbereitung. Staging-Installation nach Hostprüfung und geprüfter CI; keine automatische Bereitstellung.

## R08.27
- R08.26: vollständiger GitHub-CI-Lauf 49900985853 erfolgreich (101 Portal-, 14 Graph-, 30 HTTP- und 52 echte Chromium-Checks; Altregression, Backup/Restore, ZIP-Integrität).
- Wochenkalender mit Beraterfilter, Tagesraster-Generierung, transaktionaler Feiertagsimport, Verschiebung bestehender Termine, Serien-Stornierung (gebuchte Termine nur bei expliziter Wahl), revisionsbasierte Terminänderungshistorie und authentifizierter ICS-Export.
- Nachrichtenerzeugung für Bestätigung, Erinnerung, Änderung und Absage, MIME-Anhang, persistente Versuche und begrenzte Wiederholungen, Admin-Vorschau. SMTP-Protokolladapter mit erzwungenem TLS und genau einem explizit freigegebenen Testpostfach; kein Versand aus Cron oder Portal.
- Reiner Graph-Erstellungs-/Teams-Payloadplan mit stabiler Transaktions-ID; kein externer Graph-Schreibzugriff. Referenz: https://learn.microsoft.com/en-us/graph/api/calendar-post-events?view=graph-rest-1.0 und https://learn.microsoft.com/graph/outlook-calendar-online-meetings.
- Öffentliche tokenbasierte Einwilligungs-/Widerrufsseiten, bestätigte Einwilligungen pausieren/fortsetzen. Versand von Bestätigungscodes bleibt blockiert.
