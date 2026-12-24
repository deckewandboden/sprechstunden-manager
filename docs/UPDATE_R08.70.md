# R08.70 – Verifizierte Einzelbuchung und persönliche Terminverwaltung
- Öffentliche Einzelbuchung: E-Mail-Verifizierung, 30 Minuten exklusiver Hold, kein Kontakt vor Bestätigung, keine Buchung gegen fremde reservierte Slots.
- Bei fehlender freigegebener SMTP-Konfiguration oder HTTPS-Basisadresse wird Online-Buchung geschlossen angezeigt. Admin kann weiterhin freie Termine verwalten.
- Teilnehmer kann aus verfügbaren Terminen desselben Sprechstundentyps selbst umbuchen oder absagen; bestehende Buchungs-ID und Kalender-UID bleiben erhalten. Bei Umbuchung wird alter Slot freigegeben. Kollisionsprüfung, Arbeitszeit, Vorlauf und Graph-Belegung werden bei der Mutation erneut geprüft. Absage ist idempotent.
- Buchungshistorie, Kalenderrevisionsfolge und Versandaufträge aktualisiert; Teilnehmerhistorie in Kontaktansicht. Temporäre Anfragen nach Ablauf bereinigt, persönliche Verwaltungstoken nach 30 Tagen nach Terminende ungültig; bestätigte Fachhistorie bleibt erhalten. Dies ist keine organisationsweite Aufbewahrungs-/Anonymisierungsrichtlinie.
- Migration 028 ausschließlich additiv. Kein Überschreiben des bestehenden privaten Verzeichnisses oder der Datenbank.
- Keine Freigabe für echte Graph-Schreibvorgänge (Microsoft 365 Testmandant fehlt) oder produktive externe SMTP-Zustellung. 
- Teststatus: automatisierte Qualitätssicherung muss auf exakt diesem Code ausgeführt werden. Keine Zusicherung absoluter Fehlerfreiheit oder bildpunktidentischer Designabnahme. 
