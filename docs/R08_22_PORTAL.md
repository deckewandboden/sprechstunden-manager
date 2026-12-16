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
