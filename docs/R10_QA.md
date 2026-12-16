# R10 Alpha 1 – Prüfbericht (16.12.2026)

**Status:** PASS für den isolierten technischen Entwicklungsstand. **BLOCKED** für Live-/Produktionsabnahme.

## Version und konkrete Nachweise

- Basis: R09 Alpha 1, Git-Commit `6ed6fb34ef8cbdc2d661d22e752f3045fd68eaee`
- R10 erster Stand: `a5f1d96cf164a0fa14fbd27251c3c9f65de546ec` – [CI-Lauf #6](https://github.com/deckewandboden/sprechstunden-manager/actions/runs/49818469948), erfolgreich.
- Zweitprüfung und geprüfter R10-Code: `a56932443f81be36a8602bb0803ec50159e5bbe3` – [CI-Lauf #7](https://github.com/deckewandboden/sprechstunden-manager/actions/runs/49818881307), Job 153495516473, erfolgreich.
- PHP-Lint und JavaScript-Syntax: PASS.
- 35/35 Unit-Tests, 14/14 HTTP-, 24/24 Graph- und 29/29 Planungs-Integrationsgruppen: PASS (insgesamt 102 bestandene Tests bzw. Testgruppen).
- MariaDB 11.4 isoliert in GitHub Actions. Graph über ausschließlich CLI-testinternen synthetischen Transport, keine echte externe Nachricht und kein produktiver Tenant-Schreibvorgang. Die Verwendung eines CI-Containers begründet keine Docker-Abhängigkeit im Webspace-Betrieb.

| Prüffeld | Status | Nachweis |
|---|---|---|
| Neuinstallation, Rollen, CSRF, Landingpage | PASS | Bestehende HTTP-Regression vollständig |
| Migration R08 → R09, R09 → R10 | PASS | Bestandszahlen Benutzer/Arbeitszeiten/Buchungen/Graph-Jobs unverändert; erneute Migration idempotent |
| Organisationszeiten, persönliche Zeiten, Wechsel, Pause | PASS | DB-Tests und neue HTTP-Aktionsprüfungen |
| Feiertage, Schulferien, betriebliche Sperrtage | PASS | Region, Nichtblockierung Schulferien, Abhängigkeitsschutz, Berechnung u. a. NW, BE, SN |
| ICS-Parser | PASS | Ganztägige Daten, exklusives DTEND, Ablehnung unzulässiger Wiederholungen und Uhrzeiten, synthetische Eingabe |
| Serientermine | PASS | Atomarer Rückabbruch, Überspringen mit Protokoll, Dubletten, Rollen, Vertretung, Löschschutz |
| Lokale Umbuchung / Vertretung | PASS | Datensatz-ID erhalten, Bestätigung zurückgesetzt, Rechte, erneute Freigabe, Rückabbruch bei Konflikten |
| Outlook-Abgleich und Jobschutz | PASS (synthetisch) | Ausfall und fehlende Vertretungs-Verbindung sperren Buchung und Serie. Unklare Graph-Schreibvorgänge bleiben geschützt. |
| Öffentliche nächste Sprechstunde | PASS (lokal/HTTP) | Geplanter realer Termin, keine übersprungenen Termine, bestehender ICS/Countdown- und Landingpage-Testrahmen |
| Vollständige Browser-/Designprüfung | BLOCKED | Echter visueller Test inkl. Mobil, 200 % Zoom, Theme, Fokus noch offen. HTTP-Rendering ist keine visuelle Abnahme. |
| Original-KMK-Datei | BLOCKED | Die offizielle Downloadquelle ist bekannt; Abruf ihres ICS-Inhalts im Recherchetool nicht möglich. Parser wurde mit synthetischem ICS geprüft. |
| Vollständige Landes-/Gemeindesondertage und Ferien-Synchronisation | BLOCKED | Wiederkehrende landesweite Regeln berechnet und manuell importiert, zusätzliche lokale/einmalige Feiertage und geänderte Ferien separat abgleichen; kein automatischer Online-Abruf. |
| Outlook-Umbuchung externer Einladungen | BLOCKED | Gesperrt, bis separates externes Updateverfahren inkl. Versand-/Reconciliation-Logik implementiert und geprüft ist. |
| IONOS-Staging, realer Microsoft-365-Mandant, Teams | BLOCKED | Individuelles Staging, App-Registrierung, Testkonten und Freigabe erforderlich. |
| SMTP, Adressverifizierung, automatische Erinnerungen, Passwortwiederherstellung | BLOCKED | R11-Folgepaket. Keine vorgetäuschten Versandbestätigungen. |
| Produktion | BLOCKED | Keine Änderung an main, keine Veröffentlichung auf IONOS oder Hetzner, keine Freigabe. |

Weitere Bedien- und Betriebsdetails: [R10_PLANNING.md](R10_PLANNING.md).
