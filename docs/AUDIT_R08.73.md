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
