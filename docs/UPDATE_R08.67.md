# R08.67 – Vollständiger Austausch der Anwendung mit Datenübernahme

**Nur für den gesicherten Staging-/Testbetrieb.** Keine neue Installation der bereits vorhandenen Datenbank. Die echte Graph-/Teams-/SMTP-Produktivabnahme ist nicht Teil dieses Pakets.

## 1. Sicherung und Wartungsfenster

1. Cronjob der bestehenden Anwendung stoppen. Schreibzugriff von Benutzern und öffentliche Buchungen während des Wartungsfensters sperren. Ggf. den Zugang vorübergehend auf die eigene IP beschränken.
2. Im Hosting-Panel/phpMyAdmin vollständigen SQL-Export der bisherigen Datenbank erstellen (alle Tabellen, Struktur UND Daten, inkl. schema_migrations). Separat vollständige Sicherung der bisherigen Installationsdateien inklusive versteckter Dateien anfertigen.
3. Insbesondere private/config.json, private/mfa.key (falls vorhanden) und den kompletten Ordner private/uploads sichern. Weitere unbekannte private Laufzeitdaten separat erhalten; niemals in den Webroot legen. Datei- und Datenbanksicherung gehören zusammen. SQL-Import in einer separaten Testdatenbank prüfen.
4. Existierende Datenbank, Nutzer und Zugangsdaten beibehalten; keine Tabellen manuell löschen, keine Neuinstallation starten und keine Migrations-Prüfsummen ändern.

## 2. Sauberer Programmwechsel (kein Überschreiben des Altbestands)

1. ZIP lokal in einen **leeren neuen Ordner** entpacken. Es enthält die vollständige Anwendung, nicht nur geänderte Dateien.
2. Auf IONOS / Hetzner per SFTP einen neuen gleichrangigen Installationsordner anlegen, z.B. sprechstunde_R0867. Alle entpackten Ordner und Dateien dorthin hochladen. Versteckte .htaccess-Dateien mit übertragen. Keine Testdaten enthalten.
3. Aus dem alten Ordner die bereits vorhandenen privaten **Datendateien** in den neuen kopieren: private/config.json, private/mfa.key, private/uploads/ einschließlich Unterordner, ggf. weitere tatsächlich benötigte private Laufzeitdaten. Keine alten PHP-/JS-/CSS-Programmdateien kopieren. Keine setup.key erzeugen. Das neue private/.htaccess beibehalten; neue private Verzeichnisse nur für den PHP-Prozess zugänglich halten.
4. In der Hosting-Konfiguration DocumentRoot der bestehenden Subdomain vom bisherigen public-Verzeichnis auf sprechstunde_R0867/public setzen. Wenn diese Umstellung nicht möglich ist, im Wartungsfenster den alten Installationsordner vollständig in einen **nicht öffentlich erreichbaren** Sicherungsordner verschieben, den neuen Ordner an seiner Stelle einsetzen, den Root auf dessen public belassen. Nicht löschen/überlagern. Weder Installationswurzel noch Sicherung als öffentliche Dokumentenwurzel verwenden.
5. PHP 8.2+ mit PDO MySQL, mbstring, OpenSSL, Session, GD und cURL prüfen. PHP muss private/uploads und private/config.json entsprechend den bisherigen Berechtigungen lesen/schreiben können. Bei Hosting-OPcache ggf. PHP-Prozess/Cache über die freigegebene Hosting-Funktion neu laden. Statische Dateien haben eine neue Versionskennung.

## 3. Datenbank aktualisieren

- SSH/CLI (bevor die HTTP-Freigabe wieder erfolgt): aus dem neuen Installationsordner den Befehl `php bin/update.php --backup-confirmed` ausführen. Erst nach geprüfter Sicherung bestätigen.
- Alternativ ohne SSH: Subdomain nur für den Betreiber aufrufen. Mit dem vorhandenen Administratorkonto anmelden. Das Portal erkennt sämtliche ausstehenden Migrationen; **Datenbankupdate R08.67** wird angezeigt. Sicherung bestätigen, Datenbank aktualisieren. Kein Installationsschlüssel, kein neues Konto. Bei verpflichtender MFA ggf. zuerst MFA einrichten.
- Die Anwendung prüft alle vorhandenen Migrations-Prüfsummen. Eine unbekannte/abweichende Migration sperrt statt ungeprüft fortzufahren. In diesem Fall nicht weiterarbeiten, keine Schema-Zeilen von Hand ändern. Bestehende Landingpage-IDs/URL bleiben erhalten. Frühere Sprechstunden-Planungsdaten werden aus dem bisherigen Landingpage-Dokument in die eigenen Planungs-/Termintabellen übernommen. Das Teams-Archiv ist additiv.
- Falls die Datenbank bereits vollständig aktualisiert ist, erscheint kein Update-Dialog. Eine bestehende Installation nicht über den Einrichtungsdialog neu initialisieren.

## 4. Abnahme

Anmelden, Berater, Typen, Beratungsthemen, Landingpages, veröffentlichte URLs, Termine, Kalender, Kontakte, Fragen, Buchungen, Logos/Avatare, Farbeinstellungen prüfen. Alte Dateien nicht in die neue Struktur zurückkopieren. Die erreichbaren URLs /private/config.json, /private/mfa.key und /app/bootstrap.php müssen abgewiesen werden (404/403). Sicherungsordner nicht öffentlich erreichbar machen. Cron auf den neuen absoluten Pfad umstellen und erst nach vollständiger Abnahme wieder starten. Die automatische Teams-Archivierung ist bei erstmaliger Einrichtung ausgeschaltet; sie setzt freigegebenen Graph-Lesezugriff, Entra-Objekt-ID je Gastgeber und einen regelmäßigen Cronjob voraus.

## 5. Rückkehr zum vorherigen Stand bei Fehler

Zugang weiterhin sperren und Cron stoppen. **Vorherige Dateien UND die vor dem Update exportierte Datenbank gemeinsam** wiederherstellen, nicht nur die alte PHP-Version auf eine bereits migrierte DB setzen. Restore zunächst in isolierter Umgebung prüfen. Erst nach der Wiederherstellung und Prüfung den Zugang wieder freigeben. Altordner/Backup nicht voreilig löschen.

## R08.65 (weiterhin enthalten)

Benutzerverwaltung: direkte Bearbeitung von Kontodaten, Rollen, Profilbildern, öffentlichen Beraterprofilen und administrativer Graph-Zuordnung. Eigenes Konto ist direkt erreichbar; Selbst-Löschen und Selbst-Entzug der Administratorrolle bleiben gesperrt. Farbvorlagen werden beim ersten Speichern, Übernehmen, Umbenennen, Duplizieren oder Löschen als eigenständige Datensätze initialisiert; vorhandene Profile und aktives Unternehmensdesign bleiben unverändert. Kein zusätzliches Datenbankschema-Update erforderlich.

## R08.66

Microsoft Graph: keine funktionslose Auswahl „Laden“ mehr. Ohne Verbindung wird eine klare Leermeldung mit „+ Verbindung anlegen“ angezeigt. Die zentrale Verwaltung führt zu einem separaten Neuanlage-/Bearbeitungsformular. Im Beraterprofil werden vorhandene Verbindungen explizit zugeordnet; gemeinsame App-Credentials werden ausschließlich zentral verändert. Eine persönliche Postfachzuordnung kann mit Bestätigungsdialog entfernt werden, ohne den Mandanten oder andere Zuordnungen zu löschen. Abbrechen kehrt zur Übersicht zurück. R08.65 zu R08.66 benötigt die additive Migration 023 (Beitritts-/Austrittszeiten und Anwesenheitsintervalle); bereits gespeicherte Teilnehmer und Berichte bleiben erhalten. Bestehende private Graph-Konfiguration übernehmen.

Sprechstundenplanung: Dialog über der Sprechstundentabelle, Serienvorschau und abwählbare Termine; die zeitgleiche Belegung derselben Landingpage und desselben Beraters wird auch serverseitig verhindert. Auswertungen: eigenständiger Navigationseintrag, Aktivierungsansicht, Jahres-/Typ-/Themen-/Beraterfilter, Teilnehmerhistorie und CSV. Personenbezogene Berichte/Exporte ausschließlich administrativ nach Freigabe der Verarbeitung.


## R08.67 – zusätzliche Änderungen (Entwicklungsstand)

- Unabhängige Landingpage ohne zwingende Typbindung; Zuordnung in der Sprechstundenplanung. Bestehende URLs und Typzuordnungen bleiben erhalten.
- Einzeltermin einer Serie vollständig neu zuordenbar, ohne Termin-ID oder die anderen Serienmitglieder zu ändern. Abhängigkeiten und lokale/externe Belegung werden erneut geprüft.
- Migration 024 ergänzt dauerhafte Graph-Termin- und SMTP-Versandidentitäten; sie erlaubt NULL als optionalen Standardtyp einer Landingpage. Keine alte Migration überschreiben.
- Bei automatischem Teams-Modus wird je geplantem Einzeltermin ein Outlook-Termin mit eigenem Teams-Link angelegt. Bis zur bestätigten Synchronisation wird kein Ersatzlink ausgegeben. Bestehende manuelle Serienlinks bleiben nutzbar.
- SMTP-Adapter unterscheidet Testentwürfe, akzeptierte Versandaufträge, sichere Wiederholung und unklare Annahme. Unklare Zustellung/Graph-Schreibvorgänge werden nicht automatisch wiederholt. Ein manueller Testlauf darf eine aktive Versandwarteschlange nicht leeren.
- Externe Schreibvorgänge sind standardmäßig nicht aktiv. Die zusätzliche private Konfiguration `graph_write` und `smtp_delivery` bleibt bis zur freigegebenen Staging-Abnahme ungesetzt. Es gibt keine automatische Freigabe durch den Installer; kein Geheimnis in das Paket übernehmen.
- Ausschließlich das bereits bestehende private Konfigurationsfile und die privaten Laufzeitdaten übernehmen, nicht alte Programmdateien. Cron vor einer Migration stoppen.

**Keine Live-Freigabe.** Die echte Anbindung eines separaten Microsoft-365-Testmandanten, SMTP-Zustellung, Einzelberatung mit externen Einladungen und die übrigen noch nicht abgenommenen Produktanforderungen wurden nicht durch simulierte Adaptertests ersetzt.
