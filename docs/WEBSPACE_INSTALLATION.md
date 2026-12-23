# IONOS / Hetzner Staging (keine Produktivfreigabe)

Für einen vollständigen Dateiaustausch mit Bestandsdaten siehe **UPDATE_R08.64.md**. Die alte Anleitung zu R08.43 betrifft nur historische Releases; R08.64 erkennt sämtliche offenen Migrationen und verlangt eine Sicherungsbestätigung.

## Erstinstallation
1. Separate Testsubdomain mit HTTPS und eigener leerer MariaDB anlegen. PHP 8.2 oder neuer auswählen, PDO MySQL, mbstring, OpenSSL, Session sicherstellen. PHP CLI und Cron-Zugang prüfen.
2. ZIP lokal entpacken. Auf dem Webspace eine separate Installationswurzel (z.B. sprechstunden-staging) anlegen. Anwendungsordner app/, database/, private/, bin/ und public/ darin ablegen. Domain-Dokumentenwurzel ausschließlich auf public/ setzen. Niemals die gesamte Installation als Dokumentenwurzel verwenden.
3. Mittels PowerShell lokal einen einmaligen Schlüssel erzeugen: 
   ~~~powershell
   $bytes=New-Object byte[] 32
   $rng=[System.Security.Cryptography.RandomNumberGenerator]::Create()
   $rng.GetBytes($bytes)
   $rng.Dispose()
   $key=([System.BitConverter]::ToString($bytes)).Replace('-','').ToLowerInvariant()
   [System.IO.File]::WriteAllText("$PWD\setup.key",$key,[System.Text.UTF8Encoding]::new($false))
   ~~~
   Die Datei ausschließlich über SFTP nach private/setup.key hochladen; private/ muss für den PHP-Prozess schreibbar, aber nicht öffentlich zugänglich sein. Die Datei enthält ein Geheimnis, nicht ins Repository übernehmen.
4. HTTPS-Testsubdomain öffnen. Schlüssel, DB-Parameter, Organisation und individuelles Adminpasswort (14–72 Byte) eingeben. Bei erfolgreicher Einrichtung wird der Schlüssel entfernt und die Installation gesperrt. Lokale setup.key löschen. Prüfen, dass weder /private/config.json noch /app/bootstrap.php über HTTP abrufbar sind.
5. Als Administrator anmelden. Module aktivieren (Sprechstunden, Buchungen, Kontakte, Fragen, Kalender, Erinnerungen, Auswertungen nach Bedarf). Beraterkonto anlegen, Arbeitszeiten und Typen definieren, öffentliche Profile freigeben, Landingpage mit tatsächlichem Impressum und Datenschutz speichern und veröffentlichen. Ausschließlich synthetische Testdaten nutzen.
6. Eine öffentliche Testbuchung und Frage erstellen; Buchung stornieren, Rollengrenzen und Modulabschaltung prüfen. Alle externen Übertragungen sind gesperrt. Erinnerungswarteschlange im Testmodus prüfen.
7. Cron nur auf dem Testhost einrichten: beispielsweise alle 10 Minuten der vom Hoster dokumentierte PHP-CLI-Pfad plus absoluter Pfad /bin/process-jobs.php. Prozess schreibt Teststatus, keinen Versand. Nach ausdrücklicher Aktivierung unter Auswertungen archiviert er außerdem Teams-Anwesenheitsberichte lesend. Ohne Aktivierung erfolgt kein automatischer Graph-Abruf. Hoster-spezifische Pfade und Einstellungen vor Nutzung verifizieren.

## Updates und Wiederherstellung
1. Wartungsfenster; Cron anhalten und HTTP-Zugriff über Hosting-Konfiguration deaktivieren. Vollständiges Datenbankbackup (Transaktionssnapshot), Installationsdateien und private Konfiguration separat sichern. Zugriff auf Backups beschränken.
2. Sicherung auf einer isolierten Datenbank probeweise importieren, Tabellen/Datensätze prüfen; niemals Produktions-DB als Ziel auswählen.
3. Neue Release-Dateien bereitstellen; bestehende private/config.json und ggf. private Uploads beibehalten, nicht überschreiben.
4. Erst nach geprüfter Sicherung per SSH: PHP-CLI mit bin/update.php --backup-confirmed ausführen. Fehlercode beachten. Alte Migrationsdateien niemals verändern.
5. Erneut CLI, Anmeldung, Rollen, Formulare, Buchung, Stornierung und Cron testen. Bei Fehlern Zugriff gesperrt halten; vorherigen Code und Datenbank-Snapshot gemeinsam in wiederhergestellte Umgebung zurückspielen.
6. Erst nach Abnahme Staging öffnen. Keine automatische Produktivbereitstellung.

Graph, SMTP, Outlook, Teams und echter Versand sind in diesem Stand nicht freigegeben. Kein Versprechen aktueller externer Verfügbarkeit.

## Microsoft 365 / Graph einrichten (R08.37)

Nur Staging und ausdrücklich freigegebene Postfächer. Die Einrichtung erfolgt jetzt im Portal unter **Organisation / Stammdaten → Module → Integrationen** und anschließend **Integrationen**. Eine Bearbeitung der privaten config.json ist nicht erforderlich.

1. In Microsoft Entra eine eigene App im passenden Tenant registrieren (Single-Tenant empfohlen).
2. Verzeichnis-ID und Anwendungs-ID notieren. Unter Zertifikate und Geheimnisse einen Client Secret erstellen und **dessen Wert**, nicht ID, sicher erfassen.
3. Microsoft Graph → Anwendungsberechtigungen → Calendars.ReadBasic.All (siehe [Berechtigungsreferenz](https://learn.microsoft.com/graph/permissions-reference#calendarsreadbasicall)) bzw. passenden, eng begrenzten Kalender-Lesezugriff konfigurieren und die notwendige Administratorzustimmung erteilen. Zugriff in Exchange Online auf freigegebene Postfächer begrenzen und die wirksame Beschränkung prüfen. Unbeschränkte, parallel erteilte Rechte dürfen die Beschränkung nicht aushebeln; siehe [Exchange Application RBAC](https://learn.microsoft.com/en-us/exchange/permissions-exo/application-rbac).
4. Aktiven Berater im Portal anlegen, Tenant-ID, Client-ID und Secret eingeben. Primäre SMTP-Adresse zuordnen. Bei abweichendem UPN zusätzlich UPN oder Entra-Benutzerobjekt-ID hinterlegen.
5. Betroffene Testpostfächer ausdrücklich freigeben, **Verbindung prüfen und aktivieren**. Der Portalserver prüft per HTTPS zuerst die Entra-Client-Credentials-Anmeldung und danach den 30-Tage-Kalenderbereich jedes zugeordneten Postfachs über getSchedule. Erst wenn alle Prüfungen erfolgreich sind, werden Daten atomar in der vorhandenen privaten config.json gespeichert und der Lesezugriff aktiviert.
6. Ein synthetisches belegtes Zeitfenster im freigegebenen Outlook-Testkalender erfassen. Im Portal ein entsprechendes lokales Terminfenster anlegen (vor der Aktivierung bzw. mit einem separaten Testaufbau), prüfen, dass belegte Termine nicht öffentlich angeboten werden und direkte Buchungsversuche abgewiesen werden. Anschließend freie Zeiten kontrollieren.
7. **Gespeicherte Verbindung prüfen** für einen neuen Live-Test nutzen. Bei Secret-Rotation neuen Wert eingeben und erneut prüfen. Fehlschläge verändern die bestehende Konfiguration nicht. Deaktivieren lässt nur lokale Regeln gelten; Zugangsdaten entfernen löscht den Graph-Abschnitt bis auf Status und Revision.

PHP-cURL und ausgehendes TCP 443 zu login.microsoftonline.com und graph.microsoft.com sind erforderlich; Zertifikatsprüfung bleibt aktiv. Das private Verzeichnis muss für den PHP-Prozess schreibbar sein; config.json bleibt außerhalb des Webroots mit Dateimodus 0600. Private Konfigurationsdateien und Backups sind besonders zu schützen. Kein Secret in Git, E-Mail, Chat, Export oder Protokoll ablegen. Bis zu 20 zugeordnete Postfächer pro Installation in der Oberfläche. Unzugeordnete Berater verwenden ausschließlich lokale Regeln. Für zugeordnete Berater sperrt ein Graph-Ausfall Termine anstatt freie Verfügbarkeit vorzutäuschen.

Die Einrichtung unterstützt ausschließlich Lesezugriffe; Outlook-Schreibzugriff, Teams-Besprechungserstellung und SMTP bleiben bis zur gesonderten Freigabe gesperrt. Keine atomare Reservierung in Outlook. Der reale Tenant muss im Staging erfolgreich getestet werden; CI verwendet ausschließlich synthetische Antworten.

## R08.27 – SMTP-Testadapter, ohne produktiven Versand
Der normale Cronjob rendert ausschließlich lokale Nachrichtenentwürfe; er besitzt keinen Aufruf eines SMTP-Transports. Ein eigener CLI-Testadapter kann nach ausdrücklicher Freigabe mit einem dedizierten, vom Betreiber kontrollierten **Testpostfach** eine synthetische Nachricht senden. Kein Kontakt aus der Datenbank wird übernommen. Den folgenden Abschnitt nur in der privaten Konfiguration ergänzen, nicht in Git:
 
~~~json
{"smtp_test":{"enabled":false,"host":"smtp.example.invalid","port":587,"username":"NUR_PRIVAT_EINTRAGEN","password":"NUR_PRIVAT_EINTRAGEN","sender":"test@example.invalid","test_recipient":"probe@example.invalid"}}
~~~
 
mode muss staging sein. Nur die vom Anbieter tatsächlich unterstützten TLS-Ports 587 (STARTTLS) oder 465 (implizites TLS) einsetzen; Zertifikatsprüfung ist erzwungen. Nach Prüfung des Empfängers und ausdrücklicher Freigabe enabled auf true setzen und auf dem Staging-Host den Befehl php bin/smtp-test.php --approved-test ausführen. Anschließend wieder deaktivieren. Ein unbekannter Annahmestatus wird nicht automatisch wiederholt. Keine echte SMTP-Ausführung in CI; nur Protokoll-Fixtures. Bei fehlender Verbindung oder Berechtigung keine produktive Freigabe.
 
### Kalender und Nachrichten
- Terminraster, Wochenansicht und Änderungen bestehender Buchungen einschließlich Vertretung und zukünftiger Serien-Stornierungen. Der Serienstandard lässt gebuchte Termine stehen; deren Stornierung muss gesondert ausgewählt werden.
- Feiertage werden ausschließlich aus expliziten Daten importiert (Datum;Bezeichnung). Keine vermuteten regionalen Feiertagsregeln.
- Authentifizierter ICS-Download und stabile Kalender-ID mit Revisionsnummer; keine automatische Outlook-Einladung. Der Graph-Erstellungs-/Teams-Requestplan hat keinen Transport. Graph-Schreibzugriff bleibt blockiert.
- Die Testwarteschlange erzeugt MIME/ICS-Inhalte, zeigt Versuche und Fehlercode und wiederholt Renderfehler begrenzt. Keine produktive Auslieferung, kein versehentliches Versenden von Kontakt- oder Buchungsdaten.
- Öffentliche Bestätigungs-/Widerrufsseiten verändern Einwilligungen erst nach POST und gültigem Einmalcode. Die Bestätigungsmail wird im Staging weiterhin nicht ausgeliefert; Nutzer müssen später einen freigegebenen Versandkanal erhalten.


## R08.32 – Kontowiederherstellung und Mehrfaktor-Anmeldung
- Über „Mein Konto“ richtet der Benutzer einen zeitbasierten Authenticator (manueller Schlüssel) ein. Aktivierung erst nach Passwort- und Codeprüfung. Die zehn Wiederherstellungscodes einmalig offline sichern. Der nächste Authenticator-Code darf nicht mit dem zur Einrichtung verwendeten Code identisch sein.
- Administratoren können nach Identitätsprüfung und erneuter Eingabe ihres Passworts (bei aktivem MFA zusätzlich Zweitfaktor) für andere aktive Konten einen 30 Minuten gültigen Einmalcode ausstellen. Kein automatischer E-Mail-Versand; Code in einem vereinbarten geschützten Kanal übermitteln. Verarbeitung auf ?recover=1; kein automatischer Login, bestehende MFA bleibt bestehen, alte Sitzungen werden widerrufen.
- Betreiber-Notfall, ausschließlich in einer geschützten SSH-Sitzung und nach Identitätsprüfung: `php bin/account-recovery.php --issue-reset konto@example.invalid --confirmed-owner`. Den angezeigten Code nicht in Shell-Logs oder Tickets kopieren. Bei Verlust von Authenticator UND aller Rettungscodes ist `php bin/account-recovery.php --clear-mfa konto@example.invalid --confirmed-owner` möglich; eingerichtetem MFA, Codes und Sitzungen wird damit die Gültigkeit entzogen. Anschließend MFA neu einrichten. Kein öffentlich erreichbarer CLI-Endpunkt.
- **private/mfa.key** wird beim ersten Aktivieren erzeugt (Zugriff nur für PHP-Prozess, Modus 0600). Gemeinsam mit DB und Konfiguration getrennt, vertraulich und außerhalb des Webroots sichern. Bei Verlust nicht neu erzeugen, solange verschlüsselte MFA-Datensätze vorhanden sind; ansonsten Betreiber-Wiederherstellung je betroffenem Konto. Niemals ins Release-ZIP oder Repository übernehmen. Backup-Restore auch mit MFA-Anmeldung im isolierten Ziel prüfen.
- In der privaten config.json kann nach Einrichtung der Administratoren `"security":{"require_admin_mfa":true}` gesetzt werden. Nicht eingerichtete Admins dürfen dann ausschließlich ihr Konto/MFA einrichten, ihr Passwort ändern oder sich abmelden; das Deaktivieren aktiver MFA als Admin ist gesperrt. Standard aus, um bestehende Staging-Konten zunächst einzurichten. Vor Live-Freigabe aktivieren und am Host abnehmen.


## R08.32 – Auswertungen und Betriebsmonitor
- Datum, Sprechstundentyp und Berater filtern die aggregierten Termin- und Fragenberichte. Termine nach Beginn, Fragen nach Eingang, aktueller Status/Zuordnung. CSV enthält keine persönlichen Kontaktdaten oder Fragentexte.
- Unter Warteschlange: letzter beobachteter Cron-Aufruf, letzter abgeschlossener Testlauf, Laufhistorie, verfügbare Entwürfe, ausstehende/fehlgeschlagene Jobs. Es handelt sich nicht um tatsächliche Versandnachweise. Cron-Laufhistorie 90 Tage, keine externen Verbindungen.
- Die CI sichert und restauriert jetzt zusätzlich die neuen Tabellen sowie einen separaten MFA-Schlüssel und testet den Login eines synthetischen Kontos in der isolierten Wiederherstellungsdatenbank.


## R08.32 – Konfiguration zwischen Installationen übertragen
- Auf der Ausgangsinstallation als Administrator „Konfiguration übertragen“ öffnen und JSON herunterladen. Das Paket enthält nur freigegebene Konfiguration und den aktuellen redaktionellen Landingpage-Entwurf, keine Bestandsdaten, Benutzer, Kennwörter, OAuth-/SMTP-Konfiguration, Einwilligungen, Kalender, privaten Bilder oder MFA.
- Eine neue separate Installation (z. B. Hetzner) mit eigener DB und individuellem Erstadministrator einrichten. Vor dem Anlegen weiterer Konten, Typen, Kontakte oder Termine JSON hochladen, Vorschau kontrollieren und Import ausdrücklich bestätigen. Organisation, Branding, Typen, Themen, Zuordnungen und Buchungsregeln werden transaktional übernommen. IDs werden neu zugeordnet; externe Integrationen bleiben deaktiviert. Alle Landingpages bleiben Entwürfe.
- Danach tatsächliche Rechtslinks und Inhalte prüfen, Logo manuell aus freigegebener Originaldatei hochladen, Beraterkonten/Arbeitszeiten/Integrationen individuell konfigurieren. Erst nach Staging-Abnahme die gewünschten Landingpages veröffentlichen. Keine produktiven Daten durch diesen Transfer migrieren.

## R08.34 – White-Label-Theme-Designer
1. Im Administrationsbereich **Organisation / Stammdaten → Theme-Designer** öffnen.
2. Bereich „Organisation (Standard)“ auswählen, Farben, Schriftfamilie, Größen, Komponentenradien, Hintergrund, Header und Footer einstellen. Helle und dunkle Farben sind unabhängig; der Systemmodus nutzt die Geräteeinstellung.
3. Live-Vorschau in Hell/Dunkel und Desktop/Mobil prüfen. Speichern übernimmt das Organisationsdesign sofort. Logo und Organisations-/Anzeigename bleiben in Organisation & Branding.
4. Eine Landingpage zunächst als Entwurf speichern. Unter Theme-Designer den Landingpage-Typ wählen, „Designentwurf speichern“ und „Gespeicherten Entwurf ansehen“. Anschließend unter Landingpages ausdrücklich veröffentlichen.
5. „Organisationsdesign übernehmen“ entfernt die individuelle Gestaltung aus dem Entwurf; die veröffentlichte Seite bleibt bis zur erneuten Veröffentlichung unverändert.
6. Ein Design unter eigenem Namen als Vorlage speichern, laden, aktualisieren oder als JSON exportieren. JSON-Import erstellt eine Vorlage, aktiviert sie aber nicht automatisch. Die ganze Konfiguration (Format v2) umfasst die Vorlagen und alle Designentwürfe; v1 bleibt importierbar. Logos separat hochladen.

## R08.35 – Eigene Corporate-Schrift
Im Theme-Designer unter „Eigene Corporate-Schrift“ eine zur öffentlichen Nutzung lizenzierte WOFF2-Datei (regulärer Schnitt 400, max. 1 MB) hochladen und Nutzungsberechtigung bestätigen. Optional einen fetten Schnitt 700 ergänzen. Danach unter Typografie „Eigene Corporate-Schrift (WOFF2)“ auswählen und das Design speichern. Die Dateien werden auf demselben Host als öffentliche Font-Ressourcen bereitgestellt. Ohne hochgeladenen Schnitt greift die lokale Ersatzschrift. Bei Umzug Schriftdateien wie Logos separat übertragen; die Konfiguration enthält ausschließlich die Designauswahl. Datenbank-Backups beinhalten die hochgeladenen Schriften.

## R08.36 – Fehlerkorrekturen

Keine zusätzliche Datenbankmigration. PHP-Dateien und Paket gemeinsam aktualisieren. Bestehende Sicherungs- und Staging-Abnahmevorgaben gelten unverändert. Bei ungültiger aktiver Graph-Konfiguration bleibt die Administration erreichbar; im Integrationsmodul werden Termine bis zur Korrektur sicher gesperrt.


## R08.43 Bilddateien auf dem Webspace

Vor dem Upload vollständiges Backup von Datenbank und Webspace anlegen und prüfen.
Migration 017 wird beim ersten Aufruf nach dem Update automatisch eingespielt
(kein SSH erforderlich). Alle bisherigen Logos und Avatare werden bytegetreu
in den Ordner private/uploads/images/ übertragen. PHP benötigt dort Schreibrecht.
Die Bildpfade sind relativ zum privaten Datenverzeichnis; kein Pfad enthält
Servernamen oder eine Domain. Nur nach bestätigter Dateiübertragung wird der
alte Datenbank-BLOB entfernt. Bei Fehler bleibt der alte Datensatz erhalten.
Keine Dateien in private/uploads löschen oder per FTP überschreiben.
Für ein Restore immer die zueinandergehörigen SQL- und Dateisicherungen nutzen.


### Teams-Anwesenheitsarchiv
- Vor Nutzung Graph-Anwendungsberechtigungen und Benutzer-Zugriffsrichtlinie für den tatsächlichen Teams-Organisator prüfen; Entra-Objekt-ID je Berater hinterlegen. Cron alle 10 Minuten einrichten, dann die automatische Archivierung unter Auswertungen aktivieren. Vor Freigabe nur synthetische Testdaten.
- Erste Abholung frühestens 30 Minuten nach Terminende. Fehlende Berichte werden erneut versucht (10/30/60 Minuten, 6 Stunden, dann täglich). Bereits gespeicherte Berichte werden nicht erneut automatisch abgerufen. Gleichzeitige Cronläufe werden gesperrt.
- Die Microsoft-API liefert maximal 50 neueste Berichte je Besprechung. Lokale Berichte und Teilnehmer haben keine solche Begrenzung oder automatische Ablauffrist. Nicht mehr von Microsoft gelieferte historische Berichte können nicht rekonstruiert werden. Ausstehende Berichte und Cron-Alter im Archivierungsstatus kontrollieren.
- Löschung eines Berichts löscht die Teilnehmerdaten und sperrt den automatischen Wiederimport. Vor dem Update dokumentierte Löschungen werden über das Änderungsprotokoll nachgetragen. Ein erneuter manueller Abruf durch den Administrator ist eine ausdrückliche Wiederherstellung. Aufnahme in DB-Sicherung und regelmäßige Restore-Prüfung erforderlich. Keine Speicherung von Chat, Transkript oder unverarbeiteten Graph-Antworten.
