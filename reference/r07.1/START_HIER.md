# netstyle digital.navigator – R07_1 lokales Staging
Stand: 16.12.2026

## 1. Windows: ZIP entpacken und starten

Voraussetzung: Python 3.10 oder neuer (mit Python-Launcher py oder python im PATH). Keine weiteren Pakete erforderlich.

1. ZIP in ein eigenes Verzeichnis entpacken.
2. PowerShell im entpackten Hauptverzeichnis öffnen.
3. ` .\TEST_R07_1.ps1 ` ausführen (optionale lokale Wiederholung der automatisierten Serverprüfungen).
4. ` .\START_R07_1.ps1 ` ausführen.
5. Bei erstmaligem Start die E-Mail-Adresse des Administrators festlegen (Vorgabe: markus@example.invalid) und ein eigenes Passwort mit mindestens 12 Zeichen zweimal eingeben. Keine voreingestellten Passwörter.
6. Im Browser http://127.0.0.1:8765 öffnen und mit diesen Daten anmelden.
7. Beenden mit Strg+C. Die Testdaten bleiben im Ordner server/data erhalten.

Wenn PowerShell die Skriptausführung wegen der lokalen Richtlinie ablehnt, nach Prüfung des Skripts ausschließlich für den jeweiligen Prozess:
```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\TEST_R07_1.ps1
powershell -NoProfile -ExecutionPolicy Bypass -File .\START_R07_1.ps1
```

Der Server lauscht ausschließlich auf 127.0.0.1. Nicht öffentlich bereitstellen. Die lose HTML-Datei bzw. server/index.html direkt als Datei geöffnet ist ausdrücklich **nur** ein Designprototyp ohne Sicherheitsgrenze.

## 2. Konten und Berechtigungen prüfen

- Als Admin anmelden. Benutzer & Rollen öffnen, Berater bearbeiten/anlegen, persönliche Daten/Avatar/Profilbild und ein initiales Passwort setzen. Benutzer ohne Passwort können sich nicht anmelden.
- Unter Meine Einstellungen das eigene Passwort mit bisherigem Passwort ändern.
- Abmelden und mit dem Beraterkonto anmelden. Kalender nur für eigene Termine, keine Benutzer- oder Rollenadministration, keine Graph-Geheimnisse.
- Wieder als Admin anmelden. Kalenderansicht aller Berater verfügbar; fremde als privat markierte Outlook-Einträge zeigen nur „Termin reserviert“.
- Die Demo-Daten sind fiktiv; für echte Besucher ist diese lokale Umgebung nicht vorgesehen. Administrator setzt bei Bedarf das Passwort eines anderen Benutzers zurück. E-Mail-basierte Passwortwiederherstellung und automatische Einladungen sind noch nicht implementiert.

## 3. Microsoft Graph (lesend)

Unter Integrationen & Konnektoren eine Microsoft-Graph-Verbindung anlegen: Anzeigename, Tenant-ID, Client-ID und geheimes Client-Kennwort. Das Secret wird nur serverseitig gespeichert, nicht in der HTML-Datei. Unter Kalenderzuordnung jedem Berater die Verbindung und sein Exchange-Online-Postfach zuweisen. Verbindung testen und Kalender synchronisieren.

Voraussetzung: eigene Entra-App, Admin-Zustimmung bzw. passende Exchange-Online Application RBAC-Zuweisung für ausschließlich die benötigten Postfächer und Kalender-Leserechte. Microsoft Graph dokumentiert die Berechtigung und Exchange RBAC die Abgrenzung:
- https://learn.microsoft.com/en-us/graph/api/user-list-calendarview?view=graph-rest-1.0
- https://learn.microsoft.com/en-us/exchange/permissions-exo/application-rbac

Keine Secrets in Chat, E-Mail, HTML oder Screenshots eingeben. Das lokale Secret liegt als Datei im geschützten Arbeitsverzeichnis. Für den Produktivbetrieb sind ein Secret-Vault, HTTPS, persistente Datenbank, Zugriffsbeschränkung, Backups und ein Sicherheitsreview erforderlich.

Im lokalen Testsystem wurden echte HTTP-Endpunkte und der Graph-Requestpfad mit kontrollierten Graph-Testantworten geprüft. Ein echter Tenant wurde nicht verbunden. Outlook-Schreibzugriff, automatische Teams-Erzeugung, Verfügbarkeitsabgleich unmittelbar vor produktiven Buchungen, SMTP und serverseitiger Erinnerungsjob sind noch nicht fertig und lösen keine realen Einladungen oder E-Mails aus.

## 4. Landingpages

Organisation & Stammdaten > Landingpages. Sprechstundentyp auswählen, Inhalte und Module festlegen, Reihenfolge ändern, aktivieren und speichern. Die öffentliche Staging-Landingpage kann danach über die entsprechende Schaltfläche aufgerufen werden. Sie steht lokal ohne Login zur Verfügung, während das administrative Backend geschützt bleibt. Fragen und Testbuchungen werden serverseitig gespeichert. Keine tatsächlichen E-Mails oder Outlook-Buchungen.

## 5. Erinnerungen

„Erinnerungen pausieren“ setzt das Abonnement dieses Kontakts nur für diesen Sprechstundentyp auf inaktiv. Der Kontakt und die Historie bleiben bestehen. „Erinnerungen fortsetzen“ nimmt die Vormerkung wieder auf, sofern keine Abmeldung/Widerruf vorliegt. Eine Abmeldung erfordert eine neue Einwilligung, keine bloße administrative Reaktivierung. R07_1 verwaltet die Vormerkungen; der echte Versand ist noch nicht angeschlossen.

## 6. Layout prüfen
Layouttest.html öffnen, ausschließlich die beigefügte server/index.html auswählen und Prüfung starten. Der Test rendert Rollenansichten im Browser in 390, 768, 1366 und 1920 Pixel Breite. Prüfhinweise manuell nachsehen. Keine Live-Verbindung erforderlich. Die Datei enthält ein Testwerkzeug, kein bereits gemessenes Browserergebnis.

R07.1 bleibt lokal. Nichts aus diesem ZIP in den Webroot kopieren. Der erste Webspace-Build ist als R08 geplant. Eine Landingpage startet als Entwurf. Vor dem Aktivieren die beiden HTTPS-Links in den Stammdaten kontrollieren, Themen auswählen, dann explizit speichern. Bei Vorschau und Umordnen bleibt der Zwischenstand nur im Arbeitsspeicher. Ein Neuladen verwirft ihn.
