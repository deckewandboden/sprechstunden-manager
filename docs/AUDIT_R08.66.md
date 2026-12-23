# Soll-Ist-Abgleich R08.66 – Stand der Korrektur

Quellen: sichtbarer Projektchat, die verbindliche AGENTS.md, R08.59_WORKFLOW_DESIGNABNAHME.html (identisch mit erneut hochgeladener Datei, SHA256 be04557e5e1a00de3d36f4c372d28148892dfcf3fafcd0c7c3f4d057bc1d5038), R08.60_TEAMS_AUSWERTUNGEN_DEMO.html, R08.61_LAYOUT_LOGIK_PRUEFSTAND.html sowie aktueller PHP-Quellcode. Die HTML-Demos enthalten simulierte Daten; sie sind keine Produktions-Backends.

| Sollpunkt | Befund R08.65 / Korrektur R08.66 |
|---|---|
| Sprechstundenplanung separat von Stammdaten | Datentrennung bereits seit Migration 020. Planung war irrtümlich eine eigene Seite. Dialog über der Liste wiederhergestellt, Tabellenfelder Landingpage und Wiederholung ergänzt. Die bisherige typgebundene öffentliche Landingpage-Auflösung bleibt erhalten; ein Einzeltermin kann zeitlich verschoben werden, Änderungen der Zuordnungen einer begonnenen Serie bleiben gesperrt. Abweichung vom frei bearbeitbaren R08.59-Einzeltermin. |
| Serien & Ausnahmen | Einmalig/Wöchentlich vorhanden; 14-tägig und monatlich ergänzt, Vorschau und Auswahl. Datumsklemme am Monatsende. |
| Zeitliche Kollision | Berater, Sperrzeiten, Buchungen und Outlook vorhanden. Gleichzeitige Nutzung derselben Landingpage durch anderen Berater jetzt ebenfalls serverseitig ausgeschlossen. |
| Landingpages, Typen, Themen, Profile, Nutzer | Eigenständige Listen und Editoren vorhanden; vorhandene Regressionen erneut ausführen. |
| Löschen | Bestätigungsdialoge und Abhängigkeitsprüfung vorhanden; historische Termine absichtlich geschützt. |
| Auswertungen | Modul war bei Deaktivierung aus Navigation entfernt; Administration erhält jetzt Aktivierungs-/Hinzufügeansicht. Daten- und API-Sperren bleiben aktiv. |
| Jahres-/Themenfilter und 3 Register | Fehlten im Live-Frontend. Ergänzt. Jahresfilter und „Alle Jahre“ (2000–2100); individuelle Datumsgrenzen möglich; Einzelberatungen ohne direkte Themenzuordnung bei Themenfilter ausgenommen. |
| Historie | Berichte und Teilnehmer dauerhaft lokal in 021/022; Abruf- und Wiederholungsstatus, kein stilles Löschen. Migration 023 ergänzt Beitritt/Verlassen/Intervalle nullable, vorhandene Daten bleiben erhalten. |
| Personenauswertung | Administrator kann Teilnahmeverlauf pro Person öffnen; wiederkehrende Teilnehmer per gemeldeter E-Mail, anonyme Gäste nur pro Termin. Bei doppelten Teilnehmerrecords zählt der längste gemeldete Aufenthalt je Termin, nicht die Summe paralleler Geräte. |
| Graph-Einrichtung | „Laden“ bei leerer Registrierung war wirkungslos. Echte Verbindungsübersicht, Neuanlage, Zuordnung und Entfernen; gemeinsame Anmeldedaten zentral, individuelle Postfachzuordnung im Beraterprofil. |
| Berichtsevidenz | „Abgelaufen“ wird nicht mit „tatsächlich durchgeführt“ gleichgesetzt. Fehlende Berichte nicht als null Teilnehmer gezählt. |
| Microsoft 365 / Mail | Graph-GET, synthetische Proxy-Tests. Echte Schreibvorgänge (Teams-Erstellung, Outlook-Einladungen, SMTP) bleiben bis zur Live-Abnahme gesperrt. Kein vorgetäuschter Versand. |
| Referenzabweichungen | Teilnehmer-, Teilnehmerhistorie- und Einzelbericht-CSV ergänzt; nur für Administratoren, protokolliert, kein Browser-Cache. Viewer ausschließlich aggregiert. Keine Live-Freigabe ohne Freigabe der personenbezogenen Datenverarbeitung und realer Integration. |

Dieser Bericht enthält den Delta-Audit, keine Behauptung, dass alle denkbaren Zustände geprüft oder alle älteren Entwürfe pixelidentisch sind. Die vollständige CI-Ausführung ist gesondert nach Commit zu dokumentieren.
