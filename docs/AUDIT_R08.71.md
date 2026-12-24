# R08.71 – Soll-Ist-Matrix der 60 historischen Produktanforderungen

Quellen: AUDIT_R08_35_PRODUKTREIFE.md, R08_ROADMAP.md, AUDIT_R08.66.md, UPDATE_R08.68–70.md sowie aktuelle PHP-Module und Tests. Das priorisierte Einsatzziel laut Roadmap war die offene Sprechstunde; B/C sind teils spätere optionale Erweiterungen. Diese Matrix ist ein Quellcode-/Anforderungsabgleich, keine pauschale Funktionsfreigabe. UMGESETZT bedeutet im Code vorhanden, nicht produktiv abgenommen. TEIL = Restanforderungen, OFFEN = kein vollständiger Nachweis, BLOCKIERT = externe Abnahme nicht verfügbar.

| ID | Anforderung | Stand | Befund |
|---|---|---|---|
| A01 | Veranstaltungstypen mit Modi offen, Gruppe, Einzel | TEIL | Offene, Gruppen- und Einzelberatung implementiert; keine vollständige Abnahme aller Mischmodi. |
| A02 | Anmeldungen und Kapazitätsmodell | TEIL | Gruppenregistrierung, Kapazität und individuelle Slotreservierung; keine globale Ressourcen-/Mehrplatzbuchung. |
| A03 | Durchführungsart und Beitritt | TEIL | Online/Präsenz/Hybrid, manuelle Meetinglinks; echter Graph-Lebenszyklus nicht live abgenommen. |
| A04 | Serienlebenszyklus und nächste offene Sprechstunde | TEIL | Einmalige/Wiederholungstermine, Ausnahmen, Kalender; Einschränkung bei Zuordnungsänderung historischer Serien. |
| A05 | E-Mail-Verifizierung und Buchungsidentität | UMGESETZT | Verifizierte Einzel-/Gruppenbuchung, Token, Sperrzeit, Dedupe; Tests individual_booking/group_registration. |
| A06 | Teilnehmerseitige Stornierung und Platzfreigabe | UMGESETZT | Teilnehmerstorno, Kapazität, Historie, idempotent; Tests individual_booking/group_registration. |
| A07 | Teilnehmerseitige Umbuchung | TEIL | Einzeltermin-Umbuchung R08.70; Gruppenumbuchung fehlt. |
| A08 | Produktiver SMTP-Versand mit Safety Gates | BLOCKIERT | Native TLS SMTP und Safety Gates getestet; tatsächliches freigegebenes externes Postfach fehlt. |
| A09 | Robuste persistente Outbox | TEIL | Persistente Outbox, Guard/Dedupe, Retry/unklare Zustellung; keine externe Live-Abnahme. |
| A10 | Kommunikationsvorlagen und Archiv | TEIL | Vorlagen, Versandstatus, begrenzte Historie; vollständiges Archiv mit Aufbewahrungs-/Vorlagenrevisionen nicht nachgewiesen. |
| A11 | Double-opt-in, Terminankündigungen und Abmeldung live | TEIL | Einwilligung, Token, Widerruf, Ankündigungsauftrag; externer Versand nicht abgenommen. |
| A12 | Graph-Verfügbarkeit produktiv absichern (optional) | BLOCKIERT | Graph-Lesen und Fail-closed mit Microsoft Dev Proxy getestet; echter Tenant fehlt. |
| A13 | Outlook-/Teams-Lebenszyklus (optional) | TEIL | Graph-Adapter, Einladungs/Reconciliation-Logik; reale Kalender-/Meeting-Schreibprüfung fehlt. |
| A14 | Fragen beantworten und Antwort zustellen | TEIL | Fragen, Notiz, Antwortentwurf, freigegebene Outbox; kein Nachweis echter Zustellung. |
| A15 | Datenschutz-Auskunft und Berichtigung | TEIL | R08.71: identitätsbestätigter Datenauszug/Korrektur; verknüpfte E-Mail nicht automatisch umstellbar; manuelle Prüfung Dritter. |
| A16 | Lösch-/Anonymisierungs- und Aufbewahrungskonzept | TEIL | R08.71: acht Fristen, Löschsperren, Vorschau, Cron und lokale Bereinigung. Kontaktakten nur archiviert, externe Daten/Sicherungen separat; keine absolute Anonymitätszusage. |
| A17 | Rechtstext-/Einwilligungsnachweis und Datensparsamkeit | TEIL | Rechtstexte, Einwilligung und begrenzte Daten; organisationsspezifische Prüfung noch offen. |
| A18 | Abuse-/Rechteschutz, Sicherheitsfreigabe | TEIL | Rollen/CSRF, Passwort/MFA, HTTP/Upload, Abuse-Tests; unabhängige umfassende Sicherheitsabnahme fehlt. |
| A19 | Echte Betriebsmodi und Installationsassistent | TEIL | Installer und Update, Gates und Cron; reale Host-Preflight-/Live-Abnahme fehlt. |
| A20 | Hosting-/Release-Abnahme und Notfallplan | BLOCKIERT | Isolierte Upgrade/Restore/Apache-Tests; IONOS/Hetzner realer Stagingtest fehlt. |
| B01 | Warteliste und Nachrücker | UMGESETZT | Warteliste und atomare Nachrücklogik in GroupRegistration; technische Tests. |
| B02 | Teilnehmer- und Terminabschluss | TEIL | Teams-Berichte mit tatsächlichen Teilnahmen, Teilnehmerhistorie; keine vollständige manuelle Anwesenheitsabschlussmatrix. |
| B03 | Automatische Beraterzuordnung nach Qualifikation/Verfügbarkeit | OFFEN | Keine Qualifikations-/Round-Robin-Zuteilung. |
| B04 | Teams, Standorte und Ressourcen/Räume | OFFEN | Keine eigenständigen Raum-/Ressourcenbuchungen. |
| B05 | Automatisch rollierende buchbare Zeitfenster | TEIL | Terminplanung, Arbeitszeit/Grenzprüfung, Vorlauf/Horizont; automatisch rollierender Kapazitätsgenerator fehlt. |
| B06 | Konfigurierbare Buchungs-/Frageformulare | OFFEN | Kein versionierter konfigurierbarer Form Builder. |
| B07 | Buchungsfreigabe und private Angebote | TEIL | Entwurf/veröffentlicht und E-Mail-Verifizierung, keine private Einladung mit Freigabeworkflow. |
| B08 | Delegierbare Rollen/Rechte | TEIL | Standardrollen / Objektzugriff; keine frei delegierbare Rechte-Matrix. |
| B09 | Aufgaben, Wiedervorlagen, SLA und Eskalation | OFFEN | Aufgaben/SLA/Eskalation nicht umgesetzt. |
| B10 | Erweiterte Kontaktstammdaten | TEIL | Name/E-Mail, interne Benutzerprofile, Kontaktakte; keine Kontakt-Tags/Firmenstammdaten. |
| B11 | CSV-Import, Dublettenprüfung und Merge | TEIL | Dublettenvermeidung / CSV-Export, kein vollständiger Import-/Merge-Assistent. |
| B12 | Kontaktakte und chronologische Historie | TEIL | Kontaktverlauf/Buchungen/Fragen/Einwilligungen vorhanden, keine einheitliche Timeline aller Kommunikationsarten. |
| B13 | FAQ/Wissensbasis und Antwortbausteine | OFFEN | FAQ und Wissensbasis nicht implementiert. |
| B14 | Öffentliches Veranstaltungsportal | OFFEN | Keine öffentliche Mehrangebotsübersicht mit Filtern und stabilen Slugs. |
| B15 | Flexibler Landingpage-Blockeditor | TEIL | Landingpage-Designer und sortierbare Sektionen, kein generischer Blockeditor. |
| B16 | Medien-/Markenbibliothek und Untermarken | TEIL | Logo, Avatare, Schrift-/Designprofile; keine vollständige Medienbibliothek/Untermarken. |
| B17 | Portaltexte und Terminologie je Organisation | OFFEN | Keine frei konfigurierbare systemweite Terminologie. |
| B18 | Veröffentlichungs-/Designfreigabe | TEIL | Landingpage-Entwurf/Vorschau/Veröffentlichen/Zurücknehmen, globale versionierte Freigabe nicht vollständig. |
| B19 | Erweiterte Berichte und Kennzahlen | TEIL | Jahr, Typ, Thema, Berater, Teilnehmerverlauf, CSV; No-show/SLA/volle Funnel-Kennzahlen fehlen. |
| B20 | Skalierbare Tabellen und Bedienung | TEIL | Filter, Tabellen und Sortierung, serverseitig teilweise begrenzt; universelle Pagination nicht umgesetzt. |
| C01 | Freiwilliger Teilnehmer-Self-Service-Bereich | TEIL | Tokengebundene Terminverwaltung, keine teilnehmerweite Kontohistorie. |
| C02 | Einbettung/Buchungswidget für Kundenwebsites | OFFEN | Kein freigegebenes Embed-/Widget-Modul. |
| C03 | Marketing- und Einladungslinks/QR-Code | TEIL | Öffentliche URLs und Kalenderdateien; QR-Export nicht nachgewiesen. |
| C04 | Mehrsprachigkeit und Zeitzonen | TEIL | UTC und Organisationszeitzone; vollständiges DE/EN fehlt. |
| C05 | Weitere Benachrichtigungskanäle und Workflows | OFFEN | Kein weiterer Kanaladapter neben E-Mail. |
| C06 | Weitere Kalenderadapter | OFFEN | Kein Google/CalDAV-Adapter. |
| C07 | n8n-/CRM-Webhooks | OFFEN | Keine n8n-/CRM-Webhooks. |
| C08 | Dokumentierte REST-API | OFFEN | Keine dokumentierte öffentliche REST-API. |
| C09 | Sichere Datei-/Dokumentanhänge | TEIL | Private Bild-/Fontverwaltung, keine Dokumentanhänge in Beratungsfällen. |
| C10 | Beratungsprotokoll und Follow-up | TEIL | Fragen-/Antwort-/Notiz-Workflow, kein Beratungsprotokoll mit Follow-up. |
| C11 | Feedback und Qualitätsmanagement | OFFEN | Kein Feedback-/Qualitätsmanagementmodul. |
| C12 | Mitgliedschafts-/Teilnahmeberechtigung | OFFEN | Keine Mitgliedschafts-/Teilnahmeberechtigungsverwaltung. |
| C13 | Optionale kostenpflichtige Termine | OFFEN | Keine optionale Zahlungsintegration. |
| C14 | Erweiterte Barrierefreiheits-/Designabnahme | TEIL | Browser-Geometrie, Theme und Referenzkomponenten; exakte Bild-/WCAG-Abnahme fehlt. |
| C15 | Externer Betriebsstatus und Alarmierung | TEIL | Worker-Monitor, Retry und Zustellstatus; kein externes Alarmierungssystem. |
| C16 | Signierte Release-/Updateverwaltung | TEIL | Versionierte Migration/ZIP, keine kryptografische Release-Signaturverwaltung. |
| C17 | Vollständige neutrale Konfigurations-/Designpakete | TEIL | Konfigurationstransfer ohne personenbezogene Daten, Farbprofile, keine komplette Untermarken-/Medienportabilität. |
| C18 | Automatisierte Sicherung und Restore-Proben | TEIL | Sicherungs-/Restore-Tests, keine automatische Backupaufbewahrung. |
| C19 | Installationsübersicht für Betreiber (optional) | OFFEN | Keine mandantenübergreifende Betreiberübersicht. |
| C20 | Portabler Bestandsdatenumzug/Offboarding | TEIL | DB-/Datei-Backup, konfigurierte Exporte; kein vollständig verifizierter strukturierter Offboarding-Assistent. |

## Ergebnis
Eine vollständige Umsetzung aller 60 historischen Anforderungen ist nicht nachgewiesen. Insbesondere externe Dienste, umfangreiche CRM-Erweiterungen, Ressourcen und optionale Zahlungs-/API-/Integrationsfunktionen bleiben offen. Die Datenschutzfunktion in R08.71 deckt die lokale Anwendung ab; Datenlöschungen in fremden Systemen und Sicherungsmedien müssen unabhängig organisiert und freigegeben werden.
