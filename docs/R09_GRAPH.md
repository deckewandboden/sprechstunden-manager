# R09 Alpha 1 – Microsoft 365 / Outlook / Teams

## Betrieb und Abgrenzung

Eine unabhängige Installation je Organisation. PHP >=8.2, MariaDB/MySQL, zusätzlich
cURL mit funktionierender TLS-Zertifikatsprüfung für Graph. Kein Docker/Node/Python
in der Webspace-Laufzeit. Nur der private PHP-CLI-Worker verarbeitet Schreibaufträge.
Neue Installation aktiviert Microsoft Graph **nicht**. Kein Versand ohne Freigabe.
Die Verbindung ist delegiert je Berater, kein mandantenweiter Application-Zugriff.

R09 erweitert R08 um drei Tabellen. Bei bestehender Testinstallation: Wartungsfenster,
vollständiges DB-Backup und privates storage sichern, alte Dateien sichern, neue
Dateien übertragen und unter der PHP-Version der Anwendung
  php bin/migrate.php --backup-confirmed
ausführen. Keine Migration aus öffentlich zugänglichen PHP-Dateien. Die alte
Datenbank bleibt erhalten; erneutes Ausführen der Migration ist idempotent.
Bei neuer Installation führt der Installer beide Schemaversionen aus.

## Einrichtung (erst auf HTTPS-Staging)

1. Microsoft Entra Admin Center > App-Registrierungen > Neue Registrierung.
   Ein Mandant: unterstützter Kontotyp auf eigenes Unternehmen begrenzen,
   Mandanten-GUID im SprechstundenManager verwenden. Partner in anderen
   Microsoft-365-Mandanten: mehrmandantenfähige Entra-App für Geschäftskonten,
   im SprechstundenManager `organizations` eintragen. Tenant-Richtlinien/Consent
   der jeweiligen Organisation beachten. Keine privaten Microsoft-Konten.
2. Unter Authentifizierung Web-Plattform auswählen; **genau**
   https://IHRE-STAGING-DOMAIN/graph-callback.php eintragen (bei Unterordner
   entsprechend den vollständigen Pfad). Keine SPA- oder implizite Tokenfreigabe.
3. Zertifikate & Geheimnisse: neues Client Secret erstellen, den **Wert** sichern,
   nicht die Secret-ID. Ablaufdatum dokumentieren. Geheimnis nie in Git, E-Mail,
   Tickets oder Chat kopieren.
4. API-Berechtigungen > Microsoft Graph > Delegierte Berechtigungen:
   User.Read, offline_access und Calendars.ReadBasic. Für Einladungserstellung
   optional Calendars.ReadWrite; nicht vor der jeweiligen Freigabe genehmigen.
   Keine Application-Berechtigungen oder Mail.Send notwendig für dieses Modul.
5. Als Administrator: Organisation & Stammdaten > Integrationen & Konnektoren.
   Modus "Lesend", Tenant, Client-ID, Callback-URL und Client Secret speichern.
   Der Secret-Wert wird nicht zurückgegeben. Im Bereich Kalenderzuordnung jedem
   Berater seinen Microsoft-UPN (abweichend von Portal-Login und Kontaktadresse
   möglich) zuordnen.
6. Als jeweiliger Berater: Meine Einstellungen > Microsoft-365-Kalender >
   Mit Microsoft verbinden, eigener Microsoft-Login und Consent. Der Callback
   prüft einmaligen State, PKCE, Session, UPN und Microsoft-Objekt-ID. Danach
   Kalenderverbindung testen; eigenen Kalender und anonymisierte fremde Zeitblöcke
   (als Admin) überprüfen.
7. Erst nach Staging-Prüfung mit synthetischen Kontakten: Modus "Lesen und
   Schreiben" explizit freigeben, betroffene Berater verbinden sich erneut
   mit Calendars.ReadWrite. Microsoft-365-Lizenz/Teams-Provider prüfen.
8. Cronjob auf dem Webspace auf den privaten CLI-Befehl zeigen lassen:
   php /ABSOLUTER/PRIVATER/PFAD/bin/graph-worker.php
   z.B. jede Minute, abhängig vom Tarif. Keine öffentliche Cron-URL.
   Realen Testtermin nur mit einwilligendem Testkontakt nach Freigabe buchen,
   den Auftrag bestätigen, Zustände/Kalender/Einladung/Teams-Link prüfen und
   kontrolliert absagen. Outlook-eigener Reminder ist auf 15 Minuten eingestellt.
   Separate HTML-Erinnerungs-E-Mails folgen erst mit R11/SMTP.

## Verhalten und Sicherheit

- Deaktiviert: reine lokale Kalenderlogik. Lesend/Schreibmodus: verbindliche
  externe Verfügbarkeitsprüfung vor einer Beratungsvormerkung; wenn Microsoft
  nicht erreichbar oder keine Zustimmung vorhanden, keine verfügbaren Slots.
  Bei Bestätigung und direkt vor Erstellung wird erneut geprüft. Ein lokaler
  Mutex schützt interne parallele Buchungen; Microsoft unterstützt keine atomare
  Reservierung gegenüber gleichzeitig außerhalb der Anwendung erstellten Terminen.
- Outlook-Standardkalender, inklusive Instanzen wiederkehrender Termine, per
  calendarView. Eigener Kalender: Betreff und Zeiten. Andere Berater: ausschließlich
  belegte Intervalle, ohne Betreff, Inhalt, Teilnehmer oder Detaildaten. Keine
  Kopie fremder Kalenderdaten in der Datenbank. Bei mehr als fünf Beratern im
  Gesamtüberblick einzelne Berater auswählen, um Webspace-Timeouts zu vermeiden.
  Aktuell tabellarische Kalenderansicht, keine endgültige visuelle Kalenderabnahme.
- Keine automatische Bestätigung ungeprüfter öffentlicher Anfragen. Ein Berater
  oder Admin bestätigt bewusst; danach verarbeitet der Worker den Auftrag ohne
  manuelle Eingabe eines Teams-Links. Kein Bestätigungsstatus vor Erfolg. Erzeugte
  Einladungen durch Outlook, Teams-Link über onlineMeeting.joinUrl. Bei fehlendem
  Link eigener sichtbarer Status; keine erfundene URL. Bei Abbruch während eines
  Schreibvorgangs Status "Ausgang unklar", kein automatisches Wiederholen oder
  lokales Löschen. Vor dem Versand eindeutig gescheiterte Jobs können erneut
  freigegeben oder verworfen werden. Unklare Ausgänge benötigen manuellen
  Microsoft-Abgleich; kein automatischer Reparaturpfad in Alpha 1.
- Absagen werden an Microsoft übermittelt und erst nach Erfolg lokal als abgesagt
  markiert. Geplante/unklare Schreibaufträge blockieren Löschung. Keine externen
  Änderungen an öffentlichen Sprechstunden; deren Teams-Link bleibt manuell.
- Tokens und Client Secret sind authentifiziert verschlüsselt (AES-256-GCM);
  Schlüssel in privatem storage/graph.key (0600), außerhalb des Webroots.
  Secret- und Schlüsseldateien nie in Git. Sichern, ohne gemeinsam mit einem
  ungeschützten Datenbankexport zu verteilen. Token-Trennung entfernt lokale
  Tokens; Microsoft-Consent separat im Tenant widerrufen, wenn erforderlich.
- OAuth-Callback benötigt eine normale Top-Level-Navigation, deshalb Session-
  Cookie SameSite=Lax; weiterhin HttpOnly, Secure auf HTTPS und CSRF für POST.
- HTTP-Transport ausschließlich HTTPS zu fixen Microsoft-Endpunkten, keine
  Redirects, beschränkte Antwortgröße und Seitenanzahl. Keine Rohtokens oder
  Microsoft-Fehlertexte im Audit. Client Secret nur serverseitig.
- Konnektor prüft die lokale Kalenderverfügbarkeit; komplette Terminsynchronisation
  bei Änderungen direkt in Outlook, Umbuchungen, automatische Serie/Vertretung,
  mehrere Outlook-Kalender je Berater und vollständige Browserprüfung ausstehend.

## Prüfung und Referenzen

GitHub Actions testet Syntax, Unit-Tests, HTTP-Regression und Graph-Integration
gegen echte isolierte MariaDB mit einem synthetischen, nur CLI-intern injizierbaren
Graph-Transport. Kein live Microsoft-Tenant und keine echten Einladungen beim CI.
Live-Abnahme blockiert bis eine individuelle Entra-App und Testkonten vorliegen.

- https://learn.microsoft.com/en-us/graph/auth-register-app-v2
- https://learn.microsoft.com/en-us/entra/identity-platform/quickstart-configure-app-access-web-apis
- https://learn.microsoft.com/en-us/graph/api/calendar-list-calendarview?view=graph-rest-1.0
- https://learn.microsoft.com/en-us/graph/api/user-post-events?view=graph-rest-1.0
- https://learn.microsoft.com/en-us/graph/outlook-calendar-online-meetings
- https://learn.microsoft.com/en-us/graph/api/event-cancel?view=graph-rest-1.0
