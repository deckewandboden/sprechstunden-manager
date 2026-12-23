# R08.63 – Entwicklungsprüfstand (keine Installationsfreigabe)

## Fachliche Änderungen
- Migration 020 trennt Landingpage-Dokumente von offenen Sprechstundenplänen, speichert einzelne Vorkommen mit stabilen IDs und übernimmt bisherige Entwürfe/veröffentlichte Terminserien. Historische Veröffentlichungsstände bleiben erhalten.
- Landingpage ist Stammdatum; Sprechstundentyp, Berater, Landingpage, Themen, Zeit, Wiederholung, Format und Teams-Link werden im Planungseditor zugeordnet. Veröffentlichung von Landingpages verändert keine Pläne.
- Terminliste und Kalender sind getrennt. Kalendereinträge öffnen Einzeltermine; Serieneditor separat. Absagen, Löschungen und Konflikte erfolgen transaktional. Historie begonnener Serien bleibt geschützt. Individuell verschobene/gelöschte Serien sind gegen eine versehentliche Neugenerierung gesperrt.
- Migration 021 ergänzt konkrete Themenzuordnungen und Anwesenheitsberichte. Abgelaufene Termine sind keine nachgewiesenen durchgeführten Termine. Nur importierte Berichte liefern Teilnehmerzahlen.
- Teilnehmerhistorie ist Administratoren vorbehalten; Viewer erhalten aggregierte Zahlen, CSV enthält keine individuellen Teilnehmerdaten. Identifizierung anhand explizit gemeldeter E-Mail; anonyme Gäste bleiben pro Meeting getrennt.
- Teams-Anwesenheitsberichte werden ausdrücklich durch einen Admin abgerufen. Graph-GET, keine Kalenderanlage, Teams-Einladung, E-Mail oder anderen Graph-Schreibzugriff. Wiederverwendete Links werden zeitlich auf einzelne Vorkommen zugeordnet; uneindeutige oder unvollständige Berichte werden abgelehnt.
- Anwendungsrechte und Teams-Policy müssen je organisierendem Benutzer vor realem Abruf geprüft werden. Der Graph Explorer nutzt delegierte Berechtigungen und allein belegt er nicht, dass die App-only-Anbindung funktioniert.

## Freigabekriterien
- GitHub CI: vollständige PHP-Syntax, vorhandene Regression, neue Planungs- und Teilnehmerregression, Browser Chromium und Firefox, 6 Auflösungen und hell/dunkel, Login, Fehlerdialoge, Planen/Kollision/Verschieben/Löschen, Installation/Migration.
- Reale Testtenant-Prüfung mit expliziter Freigabe und ohne Schreibvorgänge; kein Produktivzugriff. Insbesondere authentische Teams-Berichte, echte Kalenderblockierung und App-only-Berechtigungen.
- Keine automatische Produktionsbereitstellung; kein Installationspaket für Endanwender vor Freigabe.

## Automatisierte Microsoft-Graph-HTTP-Prüfung
- Zusätzlicher CI-Job mit Microsoft Dev Proxy: echter PHP-cURL-Transport über einen ausschließlich lokalen Proxy, TLS-Prüfung aktiv, synthetische Mandanten, Postfächer und Tokens. Keine produktiven Daten oder echten Schreibzugriffe.
- Testfälle: OAuth-Fehler, Zuordnung zweier Mandanten, Outlook-Frei/Gebucht-Intervalle, HTTP 401/403/429/503, falsche Postfachantwort, Teams-Berichte mit wiederverwendetem Link und Folgeseite, fehlende Berichte und Rechtefehler.
- Explizite Kalenderaktualisierung verwirft veraltete Cache-Daten bei Fehler; Teams-Zeitdaten und -Diagnosen werden separat geprüft.
- Keine Behauptung einer echten Microsoft-365-Anbindung durch Mocking. Insbesondere Kalender-/Teams-Anlage und Mailversand bleiben gesperrt; Live-Berechtigungen, tatsächliche Zustellung und reale Anwesenheitsberichte sind nicht durch diese Tests nachgewiesen.
