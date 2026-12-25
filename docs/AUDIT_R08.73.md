# R08.73 – Umsetzung und Abnahmestatus (keine Freigabe)

## Änderungen gegenüber R08.72
- Eigene Routen für Arbeitszeitfenster, Abwesenheiten/Sperrzeiten, Feiertage und persönliche Arbeitszeit-/Abwesenheitslisten. Die normale Terminplanung zeigt keine daruntergefügten Stammdatentabellen mehr. Bestehende Editor-Deep-Links bleiben erreichbar.
- Bestehende Arbeitszeit-/Sperrdatensätze können mit gleichbleibenden IDs geändert werden. Transaktionen, Rollenprüfung, bestehende Terminreservierungen und Audit-Einträge bleiben verbindlich. Löschoperationen nutzen weiterhin den gemeinsamen Sicherheitsdialog. Keine Datenmigration erforderlich.
- Historische responsive Tabellen-Kartenregeln entfernt. Reine Tabellenpanels erhalten echte randbündige Tabellenstruktur, keine negativen Breiten; typografische und Suchfeldregeln am Originalmaster ausgerichtet.
- Vergleich der fünf zusätzlichen Arbeitszeit-/Abwesenheits-/Feiertagsrouten und persönlichen Einstellungen. Der Designer-Übersicht wird die tatsächliche Übersichtsroute zugeordnet. Zusätzliche explizite Dialogvergleiche; nicht vergleichbare Zustände erscheinen im Bericht.
- PHP-Regressionsfälle für Änderung/Fehlschlag/Rollback/Identität/Berechtigung; Browserfall für Arbeitszeit-CRUD und Abbruch der Löschaktion.
- Freigabe bleibt geschlossen, bis vollständige Termin-, Funktions-, Design- und externe Betriebsabnahme nachgewiesen sind. Die vorhandenen Referenz- und Testszenarien werden nicht als absolute Fehlerfreiheitsgarantie interpretiert.

## Weiter offen
R08.71-Anforderungsmatrix bleibt maßgeblich; insbesondere Organisationsstandard-Arbeitszeitprofile, Vertretungszuordnung und automatische Feiertags-/Ferienregeln werden durch die neuen Tabellen allein nicht erfüllt. Noch nicht vollständig verglichene Referenzdialoge/-zustände, neue Datenschutz- und Buchungszustände ohne eigenständigen Referenzentwurf, tatsächliche Microsoft-365-/SMTP-/Hosting-Tests und optionale Erweiterungen sind nicht freigegeben. Keine Produktionsbereitstellung, keine externen Aufrufe mit echten Zugangsdaten.

## Zweiter Korrekturstand
- Auswertungsdetails je Termin und je Teilnehmer als separate, zurückverlinkte Ansichten mit CSV, Terminbezug und Trennung zwischen Teams-Anwesenheit und manueller Gruppenregistrierung. Aggregatrollen erhalten keinen Zugriff auf personenbezogene Details.
- Referenzfixture mit künstlicher Frage und archivierter Anwesenheit, ausschließlich in der isolierten CI-Datenbank und anschließend entfernt. Zusätzlich werden die gerenderten RGBA-Pixel pro Vergleich gezählt; keine Datenmaskierung oder falsche Gleichheitsbehauptung.
- Alte Testannahmen an die getrennten Kalenderstammdaten und die Beraterrollen angepasst; ursprüngliche Legacy-URL bleibt getestet.

## Dritter Korrekturstand / Prüfergebnis
- Planungsdialog: Maße, Header, eigener Scrollbereich, Innenabstände, Backdrop und Bedienelemente direkt aus R08.61 übernommen. Der Planungsdialog behält die produktiv benötigten zusätzlichen Felder. Keine Funktionsfelder entfernt.
- Browserprüfung der Verwaltungseinstiege auf die getrennten Kalender-Stammdatenrouten umgestellt. Die Referenzdialoge werden vor dem nächsten Szenario geschlossen, damit kein zuvor geöffnetes Modal die Messung verhindert.
- Erste CI-Ausführung 51828875664: beide Browser jeweils 612 Geometrieprüfungen, keine Geometriefehler oder JavaScript-Ausnahmen. Alle 76 Referenzseitenvergleiche je Browser weiterhin abweichend (Chromium 1324, Firefox 1331 Komponentendifferenzen); lediglich einer von acht Dialogvergleichen je Browser war auswertbar. Der erste Lauf war keine Freigabe.
- Zweite CI-Ausführung 51829482619: PHP-Regression, Datenmigration, Apache-Webspace, Graph-Proxy und SMTP-Testadapter bestanden. Live-Test externer Microsoft-Dienste, SMTP und Zielhosting bleibt davon ausdrücklich unberührt. Browser-/Referenzprüfung wird separat ausgewertet.
- Ein pixelgenauer Nachweis erfordert außer identischer Komponentenstruktur auch dieselben Testdaten, denselben Zustand und identische Asset-Inhalte. Die echten Screenshot-Differenzen werden unmaskiert dokumentiert; abweichende Testdaten sind nicht als Designfehler oder als Nachweis exakter Gleichheit zu interpretieren. Die Freigabesperre bleibt bis zum vollständigen Nachweis bestehen.

## Erweiterte Aufbewahrung – weiterer Korrekturstand
- Einzeln abgelaufene, abgeschlossene Beratungen, beantwortete/geschlossene Fragen, Gruppenanmeldungen und widerrufene Einwilligungen sind nicht mehr ausschließlich von der Archivierung des gesamten Kontakts abhängig. Eigenständige Aufbewahrungsregeln wahren verbleibende aktive Kontaktakten und andere laufende Vorgänge. Vor einer Bereinigung werden zugehörige Zustellungen, Löschsperren, externe Schreibzustände und bei Gruppen der Veranstaltungsschutz geprüft.
- Das Bereinigungsprotokoll erhält über eine additive Migration zusätzliche Kategorie-Zähler; bestehende Protokolle bleiben unverändert. Tests decken Fristen bei aktiven Kontakten, Sperren, offene Fragen, unbekannte Zustellungen, Statistikdatensätze und wiederholte Ausführung ab.
- Dritter CI-Lauf 51830051251: alle sieben technischen Jobs einschließlich beider Browser bestanden. Die unabhängige Freigabe-Prüfung bleibt rot; es ist keine vollständige Designübereinstimmung nachgewiesen. Die neue Aufbewahrungsänderung erfordert einen erneuten vollständigen Lauf.

## Einheitliche Lösch-/Bestätigungsdialoge
- Dritter Vergleichslauf: 82 Seitenzustände je Browser, alle visuell abweichend; acht Dialogvergleiche je Browser sind jetzt tatsächlich auswertbar. Der Planungsdialog liegt nur noch bei vier abweichenden Komponenteneigenschaften je Bildschirmgröße; generische Löschdialoge waren weiterhin zu schmal und ohne spezifische Überschrift.
- Gemeinsamer Sicherheitsdialog auf 660 px Referenzbreite umgestellt, mit Datensatzbezeichnung, kontextbezogener Überschrift, Abbruch, Schließen, Tastatur-/Fokus-Rückgabe und bestätigter tatsächlicher Serveraktion. Backend-Abhängigkeitsprüfung bleibt unverändert und bindend.
- CI-Lauf 51830635653: PHP-Regression einschließlich der neuen unabhängigen Aufbewahrungstests bestanden. Der Upgrade-Test hat die korrekten elf ausstehenden Migrationen nachgewiesen; der anschließende HTTP-Test erwartete noch zehn. Die exakt erwartete Anzeige wurde aktualisiert; erneute vollständige Prüfung erforderlich.
