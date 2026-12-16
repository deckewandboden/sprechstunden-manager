# digital.navigator · Konzept-, Funktions- und Designprüfung
16. Dezember 2026 · Prüfstand R07.1 · Entscheidung für R08

**Keine Freigabe für öffentliches Hosting.** Der korrigierte Stand ist ein lokales Testsystem. Keine Installation oder Änderung bei IONOS, Hetzner, GitHub oder Microsoft. Der Webspace-Build folgt separat. Das lokale Paket enthält Beispieldaten, Python und JSON. Es darf nicht in ein öffentliches Webverzeichnis kopiert werden.

## 1. Zwei unabhängige Installationen

Für IONOS ist reguläres Webhosting als Testziel angenommen. Falls der vorhandene VPS gemeint ist, bleibt der Anwendungscode identisch. Serverkonfiguration und Deployment müssen dann gesondert abgestimmt werden. Das Produkt läuft später auf normalem Hetzner-Webspace mit PHP und MySQL/MariaDB. Keine Abhängigkeit von Docker, Python, Node-Diensten, Root-Zugang oder einem persistenten Worker.

Empfehlung für die ersten Kunden ist eine eigene Installation mit eigener Datenbank, eigenem Schlüssel, eigenem Upload- und Backup-Bereich je Organisation. Ein gemeinsamer Codebestand und identische Releases verhindern kundenspezifische Abzweigungen. Partnerberater gehören zur anbietenden Organisation und erhalten ausschließlich freigegebene Vorgänge. Ein zentrales Mehrmandantensystem würde zusätzliche Isolations- und Zugriffstests erfordern.

1. Vor Installation PHP-Version und Erweiterungen (PDO MySQL, cURL, OpenSSL, mbstring, fileinfo, ggf. sodium), Datenbankversion, TLS, HTTPS-Ausgang, SMTP, Cron-Intervall, Upload- und Laufzeitlimits pro Tarif prüfen. PHP-CLI und Web-PHP separat prüfen. Diese Vertragsdaten liegen noch nicht vor.
2. Versioniertes Release mit eingebauten Bibliotheken bereitstellen. Nur öffentliche Assets und PHP-Einstiegspunkt liegen im Webroot. Konfiguration, Logs und Upload-Originale außerhalb. Keine fest verdrahteten Hostnamen. Pfade relativ zur konfigurierten Basis-URL. Sessions und Cookies pro Installation trennen.
3. Einrichtungsassistent mit einmaligem Installationsschlüssel, Datenbanktest, Migrationen, Erstadmin und Organisationsprofil. Installer danach sperren. Leerer Start ohne netstyle-Kontakte, Kalender, Bilder, Zieladressen oder aktive Versandaufträge. Beispielprofil getrennt und optional.
4. IONOS mit separater Datenbank, Testkonten und Versand ausschließlich an freigegebene Testempfänger. Produktive Graph-Schreibrechte deaktiviert lassen. Datenbank-Migration auf leerem und befülltem Stand prüfen. Wiederholte Installation muss bestehende Daten schützen.
5. Dasselbe geprüfte Release auf Hetzner frisch installieren. Optional nur freigegebene Konfiguration, Texte, Vorlagen und Logos exportieren. Keine Passwörter, OAuth-Secrets, Sessions, Besucher- oder Testdaten übertragen. Neue Zugangsdaten einrichten. Für eine spätere Übernahme echter Buchungen wäre ein eigener Datenumzug mit ID-Abgleich erforderlich.
6. Vor Freigabe Backup zurückspielen, Testbuchung bis zur Stornierung prüfen und IONOS-Jobs abschalten. Erst danach produktiven Versand und Cron auf Hetzner aktivieren. Doppelversand durch eindeutigen Schlüssel je Ereignis, Empfänger und Fälligkeit verhindern.
7. Updates mit Versionsprüfung, Backup, SQL-Migration und dokumentiertem Rückweg. Bei nicht rückwärtskompatiblen Datenänderungen gehören Code und Datenbank gemeinsam zurückgesetzt.

Anbieterhinweise für den späteren Tarifabgleich
- https://www.ionos.de/hilfe/hosting/mysql-datenbank-einrichten/mysql-oder-mariadb-datenbank-im-ionos-konto-erstellen/
- https://docs.hetzner.com/de/managed/webhosting/webhosting-faq/

## 2. Bestätigte Befunde und Korrekturen

| Befund in R07 | Änderung in R07.1 | Prüfstand |
|---|---|---|
| Anmelde-E-Mail und internes Foto konnten öffentlich erscheinen | Nur öffentliche E-Mail oder Organisationsadresse und ausschließlich öffentlicher Avatar. Deaktivierte Kontaktdaten bleiben in der Vorschau leer. | JS und Python |
| Fremde Firmen erhielten feste netstyle-Rechtslinks | HTTPS-Felder für Impressum und Datenschutz. Öffentliche Seite verwendet Organisationsname und Standardlogo, sonst Text bei Fremdorganisation. | Test mit Vereinsdaten |
| Vorschau und Umordnen konnten veröffentlichen | Entwürfe im Arbeitsspeicher, Veröffentlichung durch Speichern. Neue Seiten starten inaktiv. | JS-Logik |
| Alle Beratungsthemen auf jeder öffentlichen Seite | Auswahl über Themen-IDs und serverseitige Prüfung. Bestehende Konfiguration ohne Liste zeigt zur Kompatibilität alle Themen bis zur nächsten Speicherung. | JS und Python |
| Überschneidungen wurden im öffentlichen Kalender anders entschieden | Gleiche Priorität nach Startzeit und ID. Deaktivierte Typen belegen keinen Termin. Rundung der Pausen angeglichen. | Python, Regression |
| Erneute Vormerkung verwies im Verlauf auf die letzte Listenzeile | Tatsächliche ID der bestehenden Vormerkung | Python |
| Kalender und Dashboard mit festem Testdatum | Serveransicht initialisiert Datum, Monat und Jahr nach Berliner Zeit, abgelaufene Einträge werden bei Berechnung des nächsten Termins ausgeschlossen. Dateidemo behält den Teststichtag. | Codeprüfung, Live-Uhrwechsel offen |
| Eigenes Adminpasswort konnte über zweiten Bearbeitungsweg ohne altes Passwort geändert werden | Aktuelles Passwort serverseitig erforderlich. Eigene Änderung über Einstellungen. Rollenwechsel und Löschung beenden betroffene Sitzungen. | HTTP für Kennwort, Sitzungswechsel noch manuell nachprüfen |
| Gleichnamige Benutzer als Kriterium für Historie | Zugriff nach Inhaber-ID. Alte Einträge ohne Zuordnung können für Berater entfallen. | Python |
| Lange Texte, leere Avatarspalte, mobile Filter und Fokus | Umbruchregeln, einspaltige Ansicht ohne Porträt, dunkler Fokus, schmale Filter gestapelt | CSS geprüft, Browser offen |

## 3. Abhängigkeiten und Pflichtprüfungen für R08

P0 blockiert eine öffentliche Installation. P1 gehört vor den regulären Kundenbetrieb. P2 ist optionaler Ausbau.

| Priorität | Bereich und Abhängigkeit | Fehler- und Abnahmeszenario |
|---|---|---|
| P0 | Organisationsprofil → Login, Portal, Landingpage, E-Mail, ICS, Export | Alle Marken, Logos inkl. hell/dunkel, Sprache, Zeitzone, Pflichtlinks und Absender pro Installation. R07.1 enthält im Login, in Demo-Daten und Teilen der Oberfläche noch netstyle. Test mit leerer Vereinsinstallation ohne einzige fremde Adresse oder Grafik. |
| P0 | Login → Benutzer → Rechte → API | R07 überträgt große Zustandsobjekte. Durch einzelne serverseitig validierte Schreiboperationen und Datenbank-IDs ersetzen. Je Rolle direkte Zugriffs- und Besitztests. Passwortreset mit Einmaltoken, Sperren, Sitzungswiderruf und MFA für Admins. |
| P0 | Profil → öffentliche Freigabe → Vertretung | Telefonnummer und Website vor Veröffentlichung bestätigen. Auch Kurzprofil und Partnername gesondert freigeben. Profilbild bleibt intern. Vertretung sieht nur notwendige Kontakte und Fragen. Aktuell filtert der Server eigene Sprechstunden primär nach geplanter Person. |
| P0 | Thema → Berater → Arbeitszeit → Abwesenheit → Feiertage → externe Belegung | Einheitliche Berechnung auf dem Server. Tatsächliche Pausenzeiten statt Schichtmitte, Vorlauf, Puffer, Buchungshorizont und Feiertagsregion. Vorübergehend nicht erreichbarer Kalender darf keinen vermeintlich freien Termin erzeugen. |
| P0 | Zeitfenster → parallele Anfragen → Buchung | Öffentliche Seite hat heute freie Zeitangabe. Nur tatsächlich verfügbare Slots anbieten. Zeitfenster in einer Transaktion pro Berater und Tag sperren. Zwei gleichzeitige überlappende Anfragen dürfen nur eine Bestätigung ergeben. |
| P0 | Änderung oder Ausfall → Ersatz → Teams-Link | Kein Meeting des verhinderten Beraters übernehmen. Sitzung neu zuordnen oder aussetzen. Bestätigte Einzelberatungen aktiv umbuchen oder absagen. Teilnehmer, Kalender, Erinnerungen und Link gemeinsam aktualisieren. Kein stilles Löschen gebuchter Termine. |
| P0 | Graph → Kalender → Buchung → Outlook | Lesepfad mit simulierten Antworten geprüft. Live-Test, Änderungs- und Löschabgleich, Listen mit mehreren Seiten, Serienausnahmen, ganztägige und mehrtägige Termine, Sommerzeit und private Betreffe testen. Eigene erzeugte Events am externen Schlüssel erkennen, sonst blockieren sie sich selbst. |
| P0 | Buchung → Einladungen → Versandwarteschlange | Graph-Schreiben, Teams-Link, SMTP und Cron fehlen. Zustände reserviert, bestätigt, fehlgeschlagen und storniert trennen. Bei Wiederholung keine doppelten Einladungen. Veraltete Jobs bei Änderung sofort verwerfen. |
| P0 | Kontakte → Fragen → Erinnerungen → Löschung | E-Mail-Dubletten über verschiedene Berater dürfen keine falsche Kontaktfreigabe oder unsichtbare Frage auslösen. Kontaktzuordnung über Vorgang und Zugriffsliste. Bestätigung der E-Mail vor erneuter Aktivierung nach Widerruf. Newsletter separat. |
| P0 | Historie → Berechtigungen → Aufbewahrung | Unveränderbare serverseitige Protokolle mit Benutzer-ID, Zeit und Feldänderung. Keine Kennwörter, Secrets oder Bilddaten im Protokoll. Lösch- und Archivierungsfristen je Organisation festlegen. |
| P1 | Module → Navigation → öffentliche Formulare → Jobs | Ein deaktiviertes Modul sperrt auch direkte Aufrufe, Exporte und geplante Jobs. Abschalten darf bestehende Daten nicht löschen. Vorher betroffene Vorgänge anzeigen. |
| P1 | Sprechstundentyp → Serie → Einzeltermin | Wiederholungsregeln, Ausnahmen und Enddatum. Einzeltermin, Folgetermine und gesamte Serie getrennt bearbeiten. Ein manuell abgesagter Termin darf bei Neuberechnung nicht erneut erscheinen. |
| P1 | Landingpage → Module → Vorschau | Vorschau und öffentliche Seite haben getrennte Renderer. Gemeinsames Template einführen. Feste Rechtszeile am Ende, Entwürfe dauerhaft speichern, Änderungen verwerfen, Version wiederherstellen und bei Wechsel vor ungespeicherten Inhalten warnen. |
| P1 | Versand → Erinnerung → Abmeldung | Einmalige Erinnerung und Serienabo klar unterscheiden. Versandzeit pro Typ. Abmeldelink, Testmail, Fehlerliste und letzter erfolgreicher Cronlauf. Pausieren erhält den Kontakt. |
| P1 | Kontakte → CSV → Weiterverwendung | Export nur mit freigegebenen Spalten und Rechten, Sonderzeichen und Tabellenformeln prüfen. Vormerkung für Termine ist keine Newsletter-Freigabe. |
| P2 | Weitere Anwendungsfälle | Persönlicher Umbuchungslink, Warteliste, optionale Präsenztermine mit Raum, Telefonberatung, Auslastungsbericht und anonymes Feedback. Für Vereine neutrale Feldnamen und optionale Organisation statt Firmenpflicht. |

## 4. Modulzuschnitt

Kern umfasst Installation, Organisation, Identität, Rechte, Audit, Konfiguration und Updates. Sprechstunden, Einzelberatung, Fragen und Erinnerungen sind einzeln aktivierbar. Kontakte dienen als gemeinsamer Dienst für Vorgänge mit Personenbezug. Arbeitszeiten und Abwesenheiten werden nur bei Terminplanung benötigt. Externe Dienste werden über getrennte Adapter angebunden. Ein Verein kann mit einer öffentlichen Präsenzsprechstunde ohne Microsoft-Konto starten. Das Abschalten von Graph erfordert eine Entscheidung über bereits synchronisierte Termine. Eine bestehende Belegung darf hierbei nicht verloren gehen.

Referenzen über unveränderliche IDs führen. Themenbezeichnungen werden aktuell teilweise als Schlüssel benutzt. Vor dem Löschen verwendeter Benutzer, Themen und Typen abhängige Datensätze mit Anzahl anzeigen und Übertragung oder Archivierung anbieten. Datenbankseitig Fremdschlüssel und Eindeutigkeitsregeln ergänzen.

## 5. Designabnahme

- 22 CSS-Quellen und das Theme-Skript stimmen bytegenau mit dem Technikportal-Master überein. Zusätzliche Regeln und die tatsächliche Darstellung benötigen weiterhin Sichtprüfung.
- 56 Ansichtsfragmente und 15 Dialogfragmente mit insgesamt 62 Tabelleninstanzen strukturell untersucht. Dabei wurden unter anderem doppelte IDs innerhalb der Fragmente, vorhandene Label-Ziele, Auswahlfeldklassen, Löschklassen und Sortiersteuerungen geprüft. Die Zahlen sind keine Anzahl eigenständiger Seiten.
- 140 JavaScript-Logikprüfungen, sechs HTTP-Testgruppen und sieben zusätzliche Python-Tests bestanden. Protokolle im ZIP. Graph verwendet kontrollierte Antworten. Kein Live-Versand.
- Browsermessung offen. Der lokale Chromium-Starter findet keine ausführbare Browserdatei. Das beigefügte Layouttest.html ist syntaxgeprüft, noch nicht im Browser ausgeführt. Es misst ausgewählte Container, Seiteninhalt und mögliche Überdeckung der Überschrift. Es erkennt keine vollständige visuelle oder funktionale Fehlerfreiheit.
- Für jede Rolle bei 390, 768, 1366 und 1920 Pixeln prüfen. Zusätzlich 320 Pixel und 200 Prozent Zoom, hell/dunkel/System, normale und kompakte Darstellung. Firefox und Edge unter Windows sowie Safari mobil. Tastaturfokus, Escape, Tabreihenfolge, Fehlermeldungen, Kontrast, leere und lange Inhalte testen.
- Dashboard und Tabellen auf vollständige Filterbreite, zurückgesetzte Filter, Sortierpfeile, Zähler und Aktionsspalten prüfen. Nur die Tabelle selbst darf horizontal scrollen. Kopfzeile darf Titel nicht verdecken.
- Bei Benutzerverwaltung, Rollen, Profil, Arbeitszeiten, Feiertagen und Abwesenheiten Bildvorschau, Auswahlkarten, lange Namen, verschachtelte Navigation und Löschbestätigung prüfen. Rot gefüllter Löschbutton bei Hover und sichtbarer Tastaturfokus.
- Kalender, Fragen, Kontakte, Verlauf und Erinnerungen jeweils mit null, einem und vielen Einträgen prüfen. Überlappungen, ganztägige Termine, lange Fragen und Statuswechsel berücksichtigen.
- Login, öffentlicher Auftritt, Vorschau, Logo auf weißem Hintergrund, Mailvorlagen, Fehlermeldungen und Modaldialoge separat ansehen. Sie werden vom Layouttest nicht vollständig abgedeckt. Derzeit kann ein weißes Standardlogo auf hellem Grund schlecht sichtbar sein. Zukünftig separate Logo-Varianten und Kontrastprüfung pro Fläche verwenden.

**Freigabeentscheidung** Lokal für die fachliche Prüfung geeignet. Ein Installationspaket für Webspace und die vollständige Browser-, Datenbank- und Integrationsabnahme stehen aus.
