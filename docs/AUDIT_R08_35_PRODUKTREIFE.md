# Produktaudit – SprechstundenManager R08.35

**Datum:** 17.12.2026 · **Prüfbasis:** Entwicklungsbranch `development/r08-foundation`, Commit `542505de8bbda03c9857cf7952738aa85f3aa20d`  
**Ziel:** aus dem vorhandenen Einzeltermin-, Redaktions- und Organisationsportal ein verkaufsfähiges Sprechstundenmanagement für Unternehmen und Vereine entwickeln.  
**Betriebsmodell:** eine Installation/eine eigene Datenbank je Organisation, gemeinsame PHP-/MariaDB-Codebasis auf regulärem Webspace; kein Docker als Laufzeitvoraussetzung, keine organisationsspezifischen Forks.

## 1. Management Summary

**Bewertung: funktionsfähiger Entwicklungskern, noch nicht produktionsreif.** Die letzte automatisierte CI ist vollständig grün (1.217 explizit gezählte Prüfungen, darunter 223 Theme-/Font-Prüfungen, 140 HTTP- und 103 Chromium-Prüfungen, zusätzlich Syntax, Backup/Restore, Migrationen und ZIP-Integrität). Das bestätigt die getesteten Funktionen der isolierten Testumgebung – nicht einen produktiven Versand, Live-Kalenderbetrieb oder Markt-/Rechtskonformität.

Der größte konzeptionelle Mangel ist die Gleichsetzung von *Sprechstunde* mit *exklusivem Einzeltermin*: Eine offene netstyle-KI-Sprechstunde (z. B. montags 11–12 Uhr in Teams, freiwilliges spontanes Kommen), eine Vereins-Gruppenveranstaltung mit begrenzten Plätzen und eine vertrauliche Einzelberatung sind fachlich unterschiedliche Veranstaltungsarten. Die aktuelle Datenbank erzwingt genau eine Buchung je Slot. Das muss im gemeinsamen Domänenmodell korrigiert/erweitert werden, bevor weitere Komfortfunktionen darauf aufsetzen.

Der Produktvorteil liegt in der Kombination aus eigener Installation, White-Label, offenen und geschlossenen Beratungsformaten, strukturiertem Fragenprozess und Kontaktmanagement; nicht in einer beliebigen Kopie anderer Terminbuchungstools. Externe Dienste sind optionale Adapter, keine Voraussetzung für eine lokale Beratung.

### Prüfmethode und Status
- Abgleich von AGENTS.md, README, Release- und Installationsdokumentation R08.22–35 mit aktivem PHP-Routing, Domänenklassen, SQL-Migrationen, Test- und Paketstruktur. Ältere Referenz-/Legacy-Klassen zählen nicht als öffentlich erreichbare Funktion.
- CI-Nachweis des geprüften Commits: [Workflow 49990163956](https://github.com/deckewandboden/sprechstunden-manager/actions/runs/49990163956). Kein neuer Testlauf, kein echter SMTP-Versand, keine Graph-Schreiboperation, keine IONOS-/Hetzner-Installation innerhalb dieses Audits.
- Marktvergleich ausgewählter offiziell dokumentierter Funktionen von Microsoft Bookings und Cal.com; keine Behauptung vollständiger Wettbewerbsparität.
- **VORHANDEN** = im Code/CI nachgewiesener Kernumfang; **TEILWEISE** = Infrastruktur oder eingeschränkte Funktion; **FEHLT** = im analysierten aktiven Funktionsumfang nicht gefunden; **BLOCKIERT** = Ready-/Live-Nachweis fehlt bzw. absichtlich gesperrt. Keine dieser offenen Aufgaben wird als PASS ausgegeben. Kein formales Penetrationstest- oder Rechtsaudit.

## 2. Bestandsaufnahme

| Bereich | Status | Nachweis/Grenze |
|---|---|---|
| Installation, Module, getrennte Datenbanken | VORHANDEN | WebInstall, Migrator, Modules, public/index.php: exakt eine Organisation je DB |
| Login, Rollen, TOTP, Recovery | VORHANDEN | PortalAuth, AccountSecurity, PasswordRecovery; vier feste Rollen; Admin-MFA-Pflicht konfigurierbar, standardmäßig aus |
| Einzeltermine und Kalenderregeln | VORHANDEN | PortalStore, BookingPolicy, CalendarWorkspace; Arbeitszeiten, Ausnahmen, Wochenserien, Nachlaufpuffer, Konflikte, interne Buchung/Transfer |
| Gruppen- und offene Sprechstunden | FEHLT | Migration 004: bookings.slot_id NOT NULL UNIQUE; Slotstatus open/booked/cancelled aus 003; keine Teilnehmer/Kapazitätsentität |
| Teilnehmer-Lifecycle | TEILWEISE | Admin/Berater verschiebt/storniert Slot; keine öffentliche terminbezogene Selbstverwaltung, Stornierung eines belegten Slots sperrt gesamten Slot dauerhaft |
| Landingpage / White-Label | VORHANDEN | fünf sortierbare Fachmodule, Entwurf/Publish/Version, 26 Themeparameter, Logo, lokale WOFF2, Vorlagen; Inhalt begrenzt auf Titel/Einleitung/Rechtslinks und fünf Module; kein zweites Branding je Organisationseinheit |
| Fragen | TEILWEISE | Fragen, Zuweisung, Status, interne Notiz, Antwortentwurf; kein ausgelieferter Antwortdialog |
| Kontakte | TEILWEISE | E-Mail + Anzeigename, Deduplizierung, Archiv/Restore, CSV; keine verifizierte Identität, Lösch-/Auskunftsworkflows oder umfassende Kontaktakte |
| Benachrichtigungen | BLOCKIERT | DeliveryQueue::process() ausdrücklich render-only; SmtpProbe/test CLI und ICS-Entwürfe; kein ausgelieferter Buchungs-/Antwort-/Opt-in-/Ankündigungsversand |
| Graph/Outlook/Teams | TEILWEISE/BLOCKIERT | GraphAvailability getSchedule optional; fehlende Postfachzuordnung bedeutet lokale Verfügbarkeit; kein Graph-Schreibtransport, kein Live-Nachweis |
| Auswertungen | VORHANDEN/TEILWEISE | Reporting: Termine/Fragen, Filter, CSV; keine tatsächliche Teilnahme, Wartelisten, Reaktionszeiten, No-shows oder Trendanalyse |
| Daten-/Konfigurationstransfer | TEILWEISE | ConfigurationTransfer v2 transportiert Konfiguration/Entwürfe/Auswahl, keine Logos/Fonts/Benutzer/Aufträge; nur frisches Zielsystem |
| Betrieb | TEILWEISE/BLOCKIERT | WorkerMonitor Testläufe, CLI, Backup-/Restore in CI; echte Hosting-/Cron-/TLS-/SMTP-/Graph-Abnahme und sichere Produktivschaltung offen |

## 3. Zielmodell

- **Offene Sprechstunde:** öffentliche Terminankündigung und optionaler Beitritt zur Laufzeit ohne zwingende Buchung; optional freiwilliges Anmelden/Erinnern; keine Erfassung tatsächlicher Teilnehmer behaupten, sofern keine Teilnahme erfasst wird.
- **Gruppensprechstunde:** ein Termin, mehrere getrennte Anmeldungen, Platzlimit, vertrauliche Teilnehmerdaten, ein gemeinsamer Raum/Meeting, individuelle Absagen, Warteliste optional.
- **Einzelberatung:** ein Platz, vertrauliche Begegnung, individuelle Buchung/Änderung, keine öffentliche persönliche Meeting-URL.
- **Gemeinsames Modell:** Veranstaltungstyp → Termin/Serie → Teilnehmeranmeldung (0..n) mit eigenem Status → separate Nachrichten-/Kalenderidentitäten und Historie. Kein Umbau durch Entfernen des UNIQUE-Index allein: aktive Kapazität, Stornohistorie, bestehende Buchungs-ID und Fremdschlüssel erhalten, additive Migration mit Bestandsmapping, Transaktions-/Konkurrenzprüfung. Eventabsage und Teilnehmerabsage sind unterschiedliche Vorgänge.
- Registrierung, Terminerinnerung und freiwillige künftige Veranstaltungsankündigungen sind getrennte Prozesse. Teilnahme-/Ankündigungsdaten minimieren; private Fragen niemals an eine Gruppe ausgeben.

## 4. Priorisierte Entwicklungs- und Abnahmematrix (60 eigenständige Arbeitspunkte)

P0 = erforderlich für einen verantwortbaren ersten regulären Einsatz mit dem jeweils beworbenen Modulumfang; P1 = leistungsfähiger Firmen-/Vereinsstandard nach Kernabnahme; P2 = optionale Differenzierung/Erweiterung, kein Zwang zur Implementierung vor erster Freigabe. Die Reihenfolge ist eine fachliche Empfehlung und keine bereits beauftragte Entwicklung. Jeder Punkt benötigt konkrete Tests; Paketgrenzen sind 20 Punkte, nicht 20 isolierte Mini-Patches.

### Paket A – P0: Produktkern, Kommunikation und Freigabe (20)

| ID | Funktion/Arbeit | Ist | Abnahmekriterium |
|---|---|---|---|
| A01 | Veranstaltungstypen mit Modi offen, Gruppe, Einzel | FEHLT | Bestands-Einzeltermine unverändert; offene Veranstaltung ohne Pflichtbuchung und separate Gruppe publizierbar; Typ-/Modulgrenzen serverseitig |
| A02 | Anmeldungen und Kapazitätsmodell | FEHLT | n Plätze pro Gruppe; parallele Anmeldung überschreitet Kapazität nicht, gleiche Person nicht doppelt; getrennte Teilnehmer-/Eventstatus und IDs |
| A03 | Durchführungsart und Beitritt | FEHLT | Online, vor Ort, Telefon oder hybrid; sichere URL/Ort, zeitlich geregelter Beitritt; private Meetingdetails nur für Berechtigte; manueller Teams-Link ohne Graph möglich |
| A04 | Serienlebenszyklus und nächste offene Sprechstunde | TEILWEISE | Einzel-/Gruppen-/offene Serie, Einzel-Ausnahme, zukünftige Serie ändern, Terminabsage mit Auswirkungen; DST, Feiertag, Kapazität und Bestandsmigration |
| A05 | E-Mail-Verifizierung und Buchungsidentität | FEHLT | Einmalig nutzbarer, zeitbegrenzter Hash-Token mit Rate-Limit, kein Adressleck; temporäre Platzreservierung mit Ablauf; ungeprüfte Eingabe reaktiviert keine Altidentität |
| A06 | Teilnehmerseitige Stornierung und Platzfreigabe | FEHLT | Geschützter individueller Link, definierte Frist, Wiederholung idempotent; nur eigener Platz frei, Historie bleibt, andere Gruppenbuchungen bleiben bestehen |
| A07 | Teilnehmerseitige Umbuchung | FEHLT | Alte Buchung bleibt bei Konflikt erhalten; atomare Umbuchung, Kapazität, Vorlauf, Puffer, Frist, Benachrichtigungsrevision |
| A08 | Produktiver SMTP-Versand mit Safety Gates | BLOCKIERT | Staging-Sperre/Testadress-Allowlist, explizite Live-Freigabe; Buchung bestätigt, Änderung/Absage/Reminder und ICS im kontrollierten Testpostfach nachweisbar; ohne SMTP kein falscher Versandstatus |
| A09 | Robuste persistente Outbox | TEILWEISE | Getrennte Revision/Message-ID, Lease/Timeout, Zustandsmodell, Retry/Dead-Letter, unbekannter SMTP-Annahmestatus, manuelle Klärung; keine externen Netzwerkaufrufe unter globalem Organisationslock; keine behauptete Exactly-once-Garantie |
| A10 | Kommunikationsvorlagen und Archiv | TEILWEISE | Pro Organisation und Ereignis Betreff/Text/sicheres HTML, Identität/Reply-To/Logo, Vorschau/Test, Platzhalter-Allowlist; abgesendete Revision bleibt nachvollziehbar |
| A11 | Double-opt-in, Terminankündigungen und Abmeldung live | TEILWEISE | Bestätigungsversand, nur verifizierte aktive Empfänger, nächste offene Veranstaltung, Widerruf unmittelbar berücksichtigt; kein Versand an Pending/Paused/Revoked, deduplizierte Aussendung |
| A12 | Graph-Verfügbarkeit produktiv absichern (optional) | BLOCKIERT | Testtenant, minimal begrenzte Mailboxrechte, Status/Fehler/Freshness; verpflichtend gemappte Berater bei Fehler nicht buchbar, lokale Berater ausdrücklich als lokal konfiguriert; keine privaten Termindetails |
| A13 | Outlook-/Teams-Lebenszyklus (optional) | FEHLT | Testtenant: erstellen/verschieben/stornieren, Event-ID/Revision, Teams-Link, genau ein gemeinsamer Termin je Gruppe, Konflikt-/Wiederanlauf-/Reconciliation-Verhalten; lokale Buchung nicht als externe Zusage ausgeben |
| A14 | Fragen beantworten und Antwort zustellen | TEILWEISE | Freigabe/Versand an verifizierten Absender, private Notizen nie versenden; nachweisbarer Versandstatus, Fehler, Rückfragen und klarer Abschluss |
| A15 | Datenschutz-Auskunft und Berichtigung | FEHLT | Identität vor Auskunft prüfen, kontaktbezogener Datenauszug mit relevanten Vorgängen, korrigieren verifizierter E-Mail, Exportrechte und Audit; keine fremden Daten |
| A16 | Lösch-/Anonymisierungs- und Aufbewahrungskonzept | FEHLT | Pro Datenkategorie konfigurierte geprüfte Regeln, Dry-run, Löschsperren bei offenen Vorgängen/zulässiger Aufbewahrung, abgelaufene Tokens, Storno/Statistik/Backups berücksichtigt; Archiv ist keine Löschung |
| A17 | Rechtstext-/Einwilligungsnachweis und Datensparsamkeit | TEILWEISE | Version/Zeit/Zweck dokumentierbar, getrennte optionale Einwilligungen, Pflichtfelder minimiert, öffentlich keine unnötigen sensiblen Angaben; kundenspezifische fachlich/rechtliche Abnahme |
| A18 | Abuse-/Rechteschutz, Sicherheitsfreigabe | TEILWEISE | Rate-Limit pro IP/Identität/Termin, Tokenmissbrauch/Enumeration, Rollen- und Objektzugriff, Uploads, XSS/CSRF/Injection, Admin-MFA und privater Webroot; unabhängige Zweitprüfung |
| A19 | Echte Betriebsmodi und Installationsassistent | TEILWEISE | Staging/Live explizit getrennt, ausgehende Adapter standardmäßig aus, Preflight PHP/DB/HTTPS/Cron/Upload/Time zone, sichere Konfigurationsprüfung, klare neutrale Live-Hinweise statt festem Staging-Footer |
| A20 | Hosting-/Release-Abnahme und Notfallplan | BLOCKIERT | IONOS-Staging mit synthetischen Daten, zweiter unabhängiger Vereinsaufbau/Hetzner nach Hostfreigabe, vollständige Regression/Browser/Rollen, getesteter Restore und Rollback, Cron/Monitoring, konkrete Freigabe je optionalem Adapter |

**A-Umsetzungsreihenfolge:** zuerst A01–A07 als gemeinsames Daten-/Buchungspaket; A08–A14 als Kommunikations-/Integrationspaket mit sicheren Testdoubles; A15–A20 parallel zur Hardening- und Abnahmeplanung, keine produktiven Schreiben ohne Freigabe. SMTP ist bei öffentlichen verifizierten Buchungen erforderlich; Graph-Schreibzugriff bleibt optional für Kunden ohne Microsoft 365. Falls für einen konkreten Use Case nicht aktiviert, entsprechendes Modul deaktivieren und nicht bewerben.

### Paket B – P1: Umfang für Unternehmen, Vereine und Beratungsorganisationen (20)

| ID | Funktion/Arbeit | Ist | Abnahmekriterium |
|---|---|---|---|
| B01 | Warteliste und Nachrücker | FEHLT | Reihenfolge, Einladungsfrist, atomare Platzvergabe, Opt-in separat; kein Überschreiten der Kapazität |
| B02 | Teilnehmer- und Terminabschluss | FEHLT | Organisator erfasst erschienen/nicht erschienen/abgesagt, Terminstatus abgeschlossen, tatsächliche Teilnehmerzahlen getrennt von Buchungen |
| B03 | Automatische Beraterzuordnung nach Qualifikation/Verfügbarkeit | FEHLT | Geeignete Berater je Thema/Typ, Round-Robin/Priorität optional, kein zugewiesener privater Konflikt |
| B04 | Teams, Standorte und Ressourcen/Räume | FEHLT | Mehrere Standorte/Teams innerhalb einer Installation, Resource-lock verhindert Doppelbelegung; keine Mandantenvermischung |
| B05 | Automatisch rollierende buchbare Zeitfenster | TEILWEISE | Nicht nur manuelle Slots/Tagesserie: definierte Buchungsfenster dynamisch mit Sperrzeiten, Vor-/Nachpuffer, Tageslimit und Kapazität |
| B06 | Konfigurierbare Buchungs-/Frageformulare | FEHLT | Sichere Felder (Telefon, Firma, Mitgliedsnummer, Auswahl, Text), optional/Pflicht je Typ, versionierte Felddefinition; Datensparsamkeit, Servervalidierung |
| B07 | Buchungsfreigabe und private Angebote | FEHLT | Optional Anfrage statt Direktbuchung; annehmen/ablehnen/ablaufen; private Einladungslinks ohne öffentliche Enumeration |
| B08 | Delegierbare Rollen/Rechte | TEILWEISE | Empfang/Moderator/Teamleiter/Redakteur getrennt; kundenbezogene Rechte, least privilege und serverseitige Matrix inklusive negativer Tests |
| B09 | Aufgaben, Wiedervorlagen, SLA und Eskalation | FEHLT | Frage-/Kontaktbezogene Aufgaben, Zuständigkeit/Frist/Status; reminders ohne doppelte Eskalation |
| B10 | Erweiterte Kontaktstammdaten | TEILWEISE | Firma, optional Telefon, Kategorie, Tags, Kontaktpräferenzen; rollenabhängige Sichtbarkeit; minimale Daten je Use Case |
| B11 | CSV-Import, Dublettenprüfung und Merge | TEILWEISE | Mapping/Vorschau/Fehlerliste, bestätigter Merge mit Historie, keine automatische Einwilligung; keine Duplikate im Wiederholungslauf |
| B12 | Kontaktakte und chronologische Historie | FEHLT | Berechtigte sehen zugehörige Buchungen, Fragen, Notizen, Aufgaben, Einwilligungen/Kommunikation als Timeline; Rechte je Eintrag |
| B13 | FAQ/Wissensbasis und Antwortbausteine | FEHLT | Kuratierte Themen, redaktioneller Entwurf/Veröffentlichung, keine automatische Publikation privater Fragen |
| B14 | Öffentliches Veranstaltungsportal | FEHLT | Einstieg statt numerischer Einzel-URL, Liste/Filter nächste offene Termine und Beratungen; stabile Slugs, QR-fähige URL, unpublished/privat ausgeschlossen |
| B15 | Flexibler Landingpage-Blockeditor | TEILWEISE | Zusätzlich Hero, Bild, Text, CTA, FAQ, Ablauf, Terminübersicht/Countdown, Karten, frei sortierbar; sichere strukturierte Inhalte, kein Raw-JS |
| B16 | Medien-/Markenbibliothek und Untermarken | TEILWEISE | Page-spezifisches Logo/Favicon/Banner/Hintergrund, Bilder prüfen/optimieren, Alttext; je Einheit konfiguriert, gemeinsam verwaltetes Fallback |
| B17 | Portaltexte und Terminologie je Organisation | FEHLT | Berater/Coach/Ansprechpartner, Sprechstunde/Veranstaltung/Training, Sie/Du-Texte; validierte Übersetzungs-/Textschlüssel statt Codefork |
| B18 | Veröffentlichungs-/Designfreigabe | TEILWEISE | Globales Theme als Entwurf, vollständige echte Vorschau Desktop/Tablet/Mobil, gezielt Termin-/Version-Publish/Restore; Font/Logo-Versionierung; keine ungeprüften globalen Live-Änderungen |
| B19 | Erweiterte Berichte und Kennzahlen | TEILWEISE | Anmeldungen vs Teilnahme, No-show, Auslastung, Wartezeiten, Bearbeitungsdauer, Top-Themen, Verlauf; aggregierte Exporte ohne PII und eindeutige Nenner |
| B20 | Skalierbare Tabellen und Bedienung | TEILWEISE | Server-Suche/Pagination/Filter, Sortierung kompletter Resultsets, keine stumm abgeschnittene Historie bei LIMIT 200/300/500; Exportrechte und mobile Bedienung |

### Paket C – P2: Optionale Erweiterungen und skalierbarer Vertrieb (20)

| ID | Funktion/Arbeit | Ist | Abnahmekriterium |
|---|---|---|---|
| C01 | Freiwilliger Teilnehmer-Self-Service-Bereich | FEHLT | Optionale persönliche Historie, eigene Anmeldungen/Fragen, Wiederbuchung; Einzelbuchung weiterhin ohne Pflichtkonto |
| C02 | Einbettung/Buchungswidget für Kundenwebsites | FEHLT | Sichere opt-in Einbettung bzw. linkbasierter Widget-Modus, explizite erlaubte Origins, kein Tracking; aktuelles frame-ancestors none nicht global aufweichen |
| C03 | Marketing- und Einladungslinks/QR-Code | FEHLT | Download PNG/PDF für spezifische Veranstaltung, Link mit stabiler Weiterleitung; keine personenbezogenen Daten im QR |
| C04 | Mehrsprachigkeit und Zeitzonen | TEILWEISE | DE/EN zunächst, lokale Datums-/Zeitdarstellung für Besucher, UTC im Backend, DST-Test; gleiche Rechts-/E-Mail-/Validierungsinhalte |
| C05 | Weitere Benachrichtigungskanäle und Workflows | FEHLT | Optional SMS/weitere freigegebene Adapter, mehrere Reminder/Nachfassen, Kosten/Opt-in/Opt-out, Limits; kein Zwang zu Drittanbietern |
| C06 | Weitere Kalenderadapter | FEHLT | Google/CalDAV je Kundenbedarf, getrennte Zugangsdaten, Fehler-/Sperrlogik, begrenzte Rechte, kein Providerzwang |
| C07 | n8n-/CRM-Webhooks | FEHLT | Versionierte Ereignisse, signierte Payloads, Secretrotation, Retry/Dedupe, keine vertraulichen Fragentexte im Standardpayload |
| C08 | Dokumentierte REST-API | FEHLT | Versionierte Endpunkte, fein begrenzte Tokens, Rate-Limits, Idempotenz, Audit, OpenAPI; kein Gesamtzustands-Write |
| C09 | Sichere Datei-/Dokumentanhänge | FEHLT | Nur bei Bedarf: private Ablage, MIME/Größe/Scanner, Zugriff/Verfall, keine öffentlichen Pfade; sensible Uploads erst nach Datenschutzfreigabe |
| C10 | Beratungsprotokoll und Follow-up | FEHLT | Private strukturierte Notizen/Maßnahmen/Wiedervorlage, Zugriff nur Zuständige; standardmäßig keine Aufzeichnung und kein sensibler Export |
| C11 | Feedback und Qualitätsmanagement | FEHLT | Freiwilliger Feedbacklink, anonyme/aggregierte Auswertung, keine sensiblen Freitexte voreingestellt; verzichtbar |
| C12 | Mitgliedschafts-/Teilnahmeberechtigung | FEHLT | Vereinsangebote öffentlich/nur Mitglieder/eingeladen; prüfbare Berechtigung und Ablauf; keine Mitgliederdaten im öffentlichen Portal |
| C13 | Optionale kostenpflichtige Termine | FEHLT | Nur bei Bedarf: externer Zahlungsanbieter, kein Speichern von Kartendaten, Storno-/Erstattungsstatus, Buchungs-/Zahlungskonsistenz, keine realen Testzahlungen |
| C14 | Erweiterte Barrierefreiheits-/Designabnahme | TEILWEISE | Tastatur, Screenreader, Zoom, Fehlermeldungen, Fokus, Kontraste, echte Geräte; fachlich definierter Standard, unabhängiger Test; Basis schon A20 |
| C15 | Externer Betriebsstatus und Alarmierung | TEILWEISE | Read-only Healthcheck ohne Secrets/PII, Störung/Queue-Lag, sicherer Alertkanal; keine Daten aus fremden Installationen zusammenführen |
| C16 | Signierte Release-/Updateverwaltung | TEILWEISE | Version, Prüfsummen, Preflight, Wartungsmodus, Backup-Bestätigung, Rollback; PowerShell 5.1/CLI, keine automatische Produktivaktualisierung ohne Freigabe |
| C17 | Vollständige neutrale Konfigurations-/Designpakete | TEILWEISE | Optionale freigegebene Logos/Fonts/Media plus Settings; Nutzungsrechte, Hash/Größe/Validierung, Import-Vorschau; keine Secrets/PII |
| C18 | Automatisierte Sicherung und Restore-Proben | TEILWEISE | Geplante verschlüsselte/zugriffsgeschützte Backup-Prozesse auf gewähltem Host, definierte RPO/RTO, Schlüsselmanagement/Restore-Prüfung, getrennt von Ziel-DB |
| C19 | Installationsübersicht für Betreiber (optional) | FEHLT | Opt-in nur technische Metadaten wie Release/Health/Support, keine Kontakt-/Frage-/Kalenderdaten und keine zentrale Kunden-DB |
| C20 | Portabler Bestandsdatenumzug/Offboarding | FEHLT | Befugter vollständiger Export, kontrollierter Import mit referenzieller Integrität, Audit und Datenplan; keine produktive Mutation ohne Freigabe |

## 5. Konkrete Risiken und Quellcodebelege

1. **Einzeltermin-Architektur (kritisch für Kernprodukt):** `database/migrations/003_consultations.sql` und `004_contacts_bookings.sql`; `PortalStore::book()`, `cancelLocked()`, aktiver Einstieg `PortalController::publicPage()` / `public/index.php`. Ein gebuchter Slot verschwindet aus öffentlicher Liste; eine Stornierung markiert den Slot cancelled. Gruppenfähigkeit benötigt Modelländerung, nicht CSS.
2. **Identität und Missbrauch:** öffentliche POST-Routen fordern Name/E-Mail/Datenschutzbestätigung und CSRF/Rate-Limit, aber keine E-Mail-Inhaberschaft für Buchung/Frage. `ContactLifecycle::findOrReactivate()` nutzt `Contacts::createOrFind()` und entfernt Archivmarkierung; Name eines vorhandenen Kontakts wird nicht überschrieben und Einwilligung nicht wiederhergestellt. Fremde E-Mail-Eingabe kann jedoch Vorgänge mit bestehender Identität verknüpfen. Kein behaupteter Datenabfluss; Korrektur vor produktiver Selbstverwaltung.
3. **Versand/Integration:** `DeliveryQueue::process()` erzeugt Renderstatus, keine Nachricht. `ReminderConsent::request()` liefert Token nur intern; public/index ignoriert ihn im Staging. `SmtpProbe` / `bin/smtp-test.php` nur Test. `GraphAvailability` ist Leseadapter. Vor echtem Netzwerkversand Outbox-Revisionen, Lease und unklaren Annahmestatus explizit modellieren. Aktuell führt die transaktionale Terminprüfung bei gemappten Beratern auch externe Verfügbarkeitsabfragen aus; Lock-/Timeout-Verhalten unter Last überprüfen. Keine atomare Outlook-Reservierung behaupten.
4. **Datenlebenszyklus:** `contacts` enthält Name/E-Mail; `contact_archives` ist reversibel. Betroffenenrechte und Lösch-/Aufbewahrungspflichten sind organisatorisch/use-case-spezifisch zu bewerten; technische Funktionen fehlen. Kein Einsatz für Gesundheits-/besonders sensible Beratung ohne gesonderte Rechtsgrundlagen-, Schutz- und Freigabeprüfung. Keine automatische Löschung, die berechtigte Aufbewahrung verletzt.
5. **Konfigurations-/Hostgrenze:** `public/index.php` verlangt genau eine Organisation, `WebInstall` setzt mode=staging; `PortalView::shell()` trägt einen Staging-Footer; CSP verweigert Fremdframes. Deshalb keine zentrale SaaS-Mandantenverwaltung, kein freies Iframe-Embedding und kein vermeintlicher Livebetrieb ohne Umbau. Eigene Kunden-Subdomain durch Host-Konfiguration, keine separate Mandantenarchitektur nötig.
6. **Bedienung bei Datenwachstum:** `PortalController::bookings()` LIMIT 500, `questions()` LIMIT 300, `contacts()` LIMIT 500; Audit LIMIT 200. Clientseitige Suche/Sortierung arbeitet auf geladener Teilmenge. Serverseitige Pagination und Berechtigungsprüfung sind für vollständige Ergebnisse nötig.
7. **Gestaltung:** `ThemeDesign`, `ThemeDesigner`, `ThemeFonts`, `LandingSections` und `PortalView`: starker Theme-Kern, kein kompletter CMS-Editor; fünf Funktionsbereiche, globales Logo und jeweils ein regulärer/fetter Upload. Globales Theme wirkt sofort, individuelle Entwürfe versioniert. Ausbau als sicherer Blockeditor, nicht freie Codeeingabe.

## 6. Abnahmeplan / Definition of Done

- Testmatrix pro Paket: vorhandene Funktionen nicht regressieren; Migration und Upgrade R08.35 mit synthetischem Bestand, saubere Neuinstallation, Datenintegrität, Backup-/Restore. Parallele Ressourcen-/Kapazitätstests, Storno/Reschedule, Fehlerabbruch, Replay, falscher Token, abgelaufener Token.
- Rollen-/Modulmatrix und öffentliche Direktaufrufe, negative Sicherheitsprüfungen, tastaturbedienbare Oberfläche in 320/390/768/1366/1920 px, 200 % Zoom, hell/dunkel, Original-Branding und neutrale Vereinskonfiguration. Echte zugängliche Testgeräte und unabhängige Prüfung zusätzlich zu CI.
- Staging der ersten netstyle-Installation (offene Teams-KI-Sprechstunde + Einzelberatung + Frage), zweite unabhängige Vereinsinstallation (Gruppe + Mitgliederoption nach Bedarf). Testpostfach und Testtenant nur nach Freigabe. Keine realen Kundendaten, keine externen Massennachrichten, keine Live-Schreibzugriffe ohne Freigabe.
- Jeder Punkt erhält PASS/FAIL/BLOCKED mit Commit, konkretem Testnachweis, Negativfall und verbleibender Einschränkung. CI grün ≠ Produktionsfreigabe. Keine Aktivierung unvollständiger optionaler Module.
- Vor Kundenvertrag: Rollen des Betreibers/der Organisation, Datenverarbeitungszwecke, zuständige Anbieter, Aufbewahrung, Support, Verantwortlichkeiten und gegebenenfalls Auftragsverarbeitung fachlich/rechtlich klären. Nicht jedes optionale Modul ist für jeden Kunden notwendig.

## 7. Markt-/Anforderungsreferenzen

- [Microsoft Bookings service description](https://learn.microsoft.com/en-us/office365/servicedescriptions/microsoft-bookings-service-description): Gruppenbuchungen, benutzerdefinierte Felder und Staff-/Booking-Funktionen; [Define your services](https://learn.microsoft.com/en-us/microsoft-365/bookings/define-service-offerings): Ort/Onlineangebot, Erinnerungen, Follow-ups, Erfassungsfelder.
- [Cal.com Seats](https://cal.com/features/seats): begrenzte Plätze, individuelle Absage, Teilnehmerdatenschutz; [Cal.com Webhooks](https://cal.com/features/webhooks): Ereignisse und signierte Integrationsnachrichten. Das sind Vergleichspunkte, keine Vorgabe zur Übernahme der Oberfläche.
- [DSGVO – amtlicher Text](https://eur-lex.europa.eu/eli/reg/2016/679/oj/deu): insbesondere Art. 5, 6, 9, 12–22, 25, 28, 32 als Rahmen für use-case-spezifische Bewertung. Dieses Audit bewertet technische Produktfunktionen, keine rechtliche Konformität.

**Empfehlung:** Nicht 60 Punkte gleichzeitig in produktivem Betrieb umsetzen. Zuerst A01–A07 als R09-Veranstaltungs- und Teilnehmerkern, dann sichere Kommunikations-/Datenschutzfunktionen und Abnahme. White-Label R08.35 behalten. Keine kundenindividuellen Forks, kein mandantenübergreifendes CRM als Pflicht und insbesondere kein eigener Zahlungs-/Video-/KI-Dienst ohne konkreten Bedarf.
