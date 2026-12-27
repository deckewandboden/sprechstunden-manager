# Verbindliche Restpunkteliste – SprechstundenManager R08.74nv

**Freigabe:** GESPERRT. Keine Installations-ZIP und keine Änderung am Produktivsystem. Die unveränderte HTML-Vorlage R08.61 bleibt der maßgebende Master (SHA-256 `8776f317fa9253234c4e0379bec3dcabd030393ea2093cc58ffbefd2589f74a`). Nur tatsächliche bestanden dokumentierte Prüfungen setzen einen Punkt auf erledigt.

| Nr. | Offener Punkt / Fehler | Status / nächste verbindliche Prüfung |
| --- | --- | --- |
| 01 | Planungsaktion Desktop: 2,15 px Breiten-/Positionsdifferenz nach Ersatz des nicht darstellbaren Vollbreiten-Plus. | Korrektur R08.74nq im Branch; erneuter exakter Vergleich beider Browser ausstehend. |
| 02 | Arbeitszeiten System-Dunkelmodus: vier falsche Eingabeflächen. | Korrektur R08.74np: gleicher Token wie Originalzeile; 24 Farbzustände in beiden Browsern erneut prüfen. |
| 03 | Arbeitszeiten dunkles Corporate-Profil: Feldrahmen im Übergang falsch gemessen; äußere Kontur bestätigt. | Referenzrahmen implementiert R08.74nn, natürliche CSS-Transition-Abnahme R08.74nt; exakte Farbe nach Übergang ausstehend. |
| 04 | Mobile Tabellen: Datum/Jahreszahl unzulässig umgebrochen (auch in der Vorlage). | Korrektur R08.74nv im zentralen Tabellenbaustein; echte Datensätze in vier Bereichen und drei schmalen Breiten prüfen. |
| 05 | Visuelle Gesamtübereinstimmung: Rohbildvergleiche weichen weiterhin ab. | Jeder verbleibende Original-/Ist-Ausschnitt ist in tatsächliche Layoutfehler, abweichende Testdaten, bewusst behobene Vorlagenfehler oder neue angeforderte Funktionen zu unterscheiden. Fehler korrigieren, erneute Abnahme. Unveränderte strenge Rohbildschranke; kein pauschales „bestanden“. |
| 06 | Vollständige Designabdeckung: kombinierte Master-Systemansicht (Login/Installation/Konto), persönliche Profil-/Passwortdialoge und weitere Bestätigungen; zusätzliche echte Seiten ohne direkte Masteransicht (Datenschutz, Einzelbuchung, Verwaltungseditoren). | Alle vorhandenen gemeinsamen Komponenten weiter prüfen; fehlende direkt freigegebene Ansichten ausdrücklich als offene Referenzabdeckung ausweisen, nicht stattdessen eine unsichere Sammelmaske erzeugen. |
| 07 | Vollständige Funktions-/Beziehungsabnahme des aktuellen Codes (Planung, Kalenderkollisionen, Module, Stammdaten, Rollen, Veröffentlichungen, Landingpages, Fragen, Buchungen, Erinnerungen, Profile, Auswertungen, Graph). | Technische CI-Rückkopplung nach jeder Korrektur. R08.74nl Chromium-Funktionsprüfung ohne Fehler, alle sechs technischen R08.74ns-Jobs bestanden; aktuelle Version in beiden echten Browsern vollständig erneut testen. |
| 08 | Historische Anforderungen, vollständige Datenhistorie, Aufbewahrung/Anonymisierung. | Historische Soll-Ist-Matrix und jeweilige Falltests abgleichen; lokales Archivtest-Szenario mit 55 Teams-Berichten trotz 50 sichtbarer Reports, Schutz vor Wiederherstellung gelöschter Daten und Aufbewahrungstests vorhanden. Neuester Stand erneut vollständig prüfen. |
| 09 | Microsoft 365 live: Outlook, Teams, Benutzer, Kalender, Anwesenheit, Berechtigungen. | 41/41 native Prüfungen über abgeschotteten Microsoft Dev Proxy in R08.74ns bestätigt. Echte Mandanten-/Postfach-/Teams-Live-Abnahme nicht erledigt (kein isolierter autorisierter Microsoft-365-Testmandant verfügbar). Keine echten Kundendaten oder Einladungen im Test. |
| 10 | E-Mail, Zielhosting, Bestandsdatenmigration und Wiederherstellung. | Isolierte native SMTP-/Apache-/PHP-/MariaDB- und Upgrade-Prüfungen bestanden; echter freigegebener SMTP-/Webspace-Zieltest weiterhin offen. Daten des Live-Systems nicht ändern. |
| 11 | Release-Integrität / Komplett-ZIP. | Paketmanifest und Ausschluss veralteter Dateien bereits isoliert geprüft. Aktuelle Freigabe erfordert alle technischen Jobs, beide Browserberichte desselben Commits, exakten Master-SHA, vollständige visuelle/inhaltliche Abdeckung und Live-Nachweise. Erst danach vollständige ZIP für PHP/MariaDB, Library-Speicherung und Download. |

## Nachweisbar korrigiert, weiterhin Regression

- Dunkler Kontrast der neutralen Abbrechen-Aktion: tatsächlicher R08.74nl-Chromium-Lauf ohne Kontrastfehler.
- Hochkontrast-Auswahlfarbe: R08.74nn-Firefox, vier explizite/systemgesteuerte dunkle Zustände mit exakt gelbem Checkbox-Akzent (255/212/0).
- Benutzer-/Profilverwaltung, echte Bildoptimierung, persönliche Graph-Zuordnung, MFA, Gruppenumbuchung, Tabellenfilter und Paginierung sowie 35 R02-Gestaltungsfälle: tatsächlicher R08.74nl-Funktionslauf erfolgreich.
- Graph-Schreibvorgänge (POST, PATCH, DELETE), Eigentumsprüfung und lokaler unveränderlicher Transaktionsschlüssel: 41/41 Tests über Dev Proxy R08.74ns.
- Herkunftssicherung der Freigabenachweise: R08.74nu, Logiktest gegen falschen Master, alten Commit, doppelte Browserberichte, fehlende Ansichten und Pixelabweichungen bestanden.

Die Liste enthält sämtliche aktuell identifizierten offenen Fehler und Abnahmeblocker. Jeder neu gefundene Fehler wird ergänzt; unbekannte Fehler können nicht im Voraus als behoben erklärt werden. Ein Punkt bleibt offen, bis sein tatsächlicher Prüfnachweis erfolgreich ist.
