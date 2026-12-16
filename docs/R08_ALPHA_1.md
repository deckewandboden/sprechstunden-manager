# SprechstundenManager R08 — Alpha 1 / Entwicklungsstand

**Nicht zur Produktion freigegeben.** Ausgangspunkt R07.1; Entwicklung auf `r08-php-foundation`.
Die Laufzeit setzt ausschließlich PHP >= 8.2 (8.3/8.4 empfohlen), PDO MySQL,
MariaDB/MySQL, mbstring, OpenSSL, fileinfo und Sessions voraus. Keine Server-Docker-,
Node- oder Python-Abhängigkeit. Python und MariaDB-Servicecontainer dienen nur dem isolierten Test.

## Implementiert im Quellcode (Laufzeitabnahme ausstehend)

- Einmal-Installer, erzeugter Installationsschlüssel, Datenbankschema, Erstadministrator,
  Login, Logout, Passwortänderung, Admin-Zurücksetzung, Rollenprüfung und CSRF.
- Eine Installation und eigene Datenbank je Organisation; Branding, Organisationsdaten,
  Rechtslinks, Benutzer-/Partnerprofile mit separatem Profilbild und öffentlichem Avatar.
- Module und Abhängigkeiten, Sprechstundentypen und Beratungsthemen, Standardberater,
  Arbeitszeiten/Pausen, manuelle Abwesenheiten und Schließtage, Kalender,
  lokale Buchungsanfragen und transaktionale Kollisionsprüfung, manuelle Bestätigung.
- Sprechstunden erstellen, bearbeiten, absagen, anschließend löschen; Beratungstermine
  stornieren und anschließend löschen. Fragenzustände mit Historie, Kontaktverwaltung,
  CSV-Export, Vormerkungen mit getrenntem Status; kein Newsletterversand.
- Entwurf/Veröffentlichung einer öffentlichen Seite pro Typ, wählbare Module und passende
  Beratungsthemen, Beraterprofil, Countdown, Teilnahmebutton mit gesetztem gültigen
  Link und laufender Sprechstunde, Kalenderdatei, zweistufiges Frageformular.
- Original-CSS des bereitgestellten Technikportal-Designmasters eingebunden; eigener
  PHP-Shell- und JS-Adapter. Responsive Kontrolle / visuelle Abnahme nach Laufzeittest.

## Offene Freigabepunkte

Graph OAuth, Microsoft-365-Belegungsabgleich und private externe Termine nur als
Belegt-Zeiten, Teams-Einladungen, SMTP, E-Mail-Passwortwiederherstellung,
Double-Opt-in, Versand- und Erinnerungsjobs, automatische Sprechstundenserien,
automatische Vertretung/Feiertags- und Ferienimporte, Umbuchung, Rollenkonfiguration
über feste Rollen hinaus, Datenschutz-/Aufbewahrungskonzept, Backup/Restore und
Updateverfahren. Externe Dienste werden nicht simuliert: bestätigte lokale Termine
sind keine Outlook-Termine; der öffentliche Buchungsdialog nimmt eine lokale Anfrage
entgegen. Vormerkung ist noch kein bestätigtes Erinnerungsabonnement.
Die lokale Verfügbarkeit berücksichtigt keine Outlook-Kalender.

## Staging-Anforderungen (erst nach grünem Integrationstest)

1. Gesonderte IONOS-Staging-Subdomain, TLS aktiv, PHP-Version/Erweiterungen prüfen.
2. Leere separate MariaDB/MySQL-Datenbank samt dediziertem Benutzer anlegen.
3. Nur app, bin, migrations, public und storage aus dem freigegebenen Release hochladen.
   Domain-Webroot zwingend auf `public` setzen, nicht auf den Projektordner.
   Andere Ordner dürfen über HTTP nicht erreichbar sein. Bei nicht konfigurierbarem
   Webroot Installation abbrechen und alternative Verzeichnisstruktur abstimmen.
4. Rechte: PHP darf im privaten `storage` schreiben; sonst keine öffentlich schreibbaren
   Verzeichnisse. Auf Windows `bin/NEW_SETUP_KEY.ps1` ausführen oder mit PHP-CLI
   `php bin/setup-key.php`. Schlüssel vertraulich behandeln und privat in
   `storage/setup.key` ablegen.
5. Staging-URL öffnen, Einrichtung mit individuellem Schlüssel und eigenen
   Datenbankdaten durchführen. Kein voreingestelltes Passwort. Anmeldung und
   gesperrten Installer prüfen. Ausschließlich synthetische Testdaten.
6. Rechte und sichtbare Seiten je Rolle prüfen, danach CSS/Responsive und Regression.
   Keine produktiven Daten, E-Mails oder Microsoft-Verbindungen bis zur Freigabe.

## Testbefehle

```sh
find app public bin tests -name '*.php' -print0 | xargs -0 -n1 php -l
node --check public/assets/sm.js
php tests/unit.php
# tests/integration_http.py nur auf einer isolierten leeren Testdatenbank und mit SM_TEST_ISOLATED=1
# sowie SM_TEST_DB_HOST, SM_TEST_DB_PORT, SM_TEST_DB_NAME,
# SM_TEST_DB_USER und SM_TEST_DB_PASSWORD starten.
python3 tests/integration_http.py
```

Der Workflow `tests/r08-ci.yml.template` enthält den vollständigen Ablauf zum
Einrichten von GitHub Actions unter `.github/workflows/r08-ci.yml`. Er enthält
ausschließlich Testwerte; keine echten Kunden-/Produktivdaten oder Secrets.
