# R08.68 – Kommunikation und Kalenderanbindung

Die neue Datenbankmigration ergänzt Versandhistorie, verschlüsselte Zustellinformationen und persistente Graph-Identitäten für individuelle Beratungsbuchungen. Sie entfernt keine bestehenden Datensätze. Die private Installation, Konfiguration, Bilder und MFA-Schlüssel müssen vor einem Update vollständig gesichert werden.

## Betreiberkonfiguration

Die externe Verarbeitung bleibt ohne ausdrückliche Freigabe deaktiviert. Für Bestätigungsmails, Fragenantworten, Passwort-Wiederherstellung und Terminankündigungen sind in `private/config.json` die bereits dokumentierte, freigegebene `smtp_delivery`-Konfiguration und eine feste eigene HTTPS-Basisadresse `public_base_url` erforderlich (z. B. `https://test.example.invalid/`, nicht die reale produktive Adresse für Tests). Schlüsseldatei `private/mfa.key` nicht austauschen; sie wird auch zur Verschlüsselung der Zustellinformationen verwendet. Für ältere bereits bestätigte Einwilligungen ohne verschlüsselte Widerrufsinformation wird keine automatische Terminankündigung erzeugt.

Individuelle Teams-/Outlook-Einladungen werden nur bei zusätzlichem `graph_write.booking_enabled: true` und freigegebenem Beraterpostfach erzeugt. In Staging ist zusätzlich `graph_write.booking_test_recipient` als dedizierte Testadresse erforderlich; alle anderen Empfänger sind gesperrt. Die Freigabe gilt für zukünftige gebuchte Termine mit der zugeordneten App. Der Cron-Dienst verarbeitet die Termine und den Versand. Unklar bestätigte externe Schreibvorgänge werden nicht automatisch wiederholt.

Die reale Microsoft- und SMTP-Abnahme muss mit isolierten Testpostfächern und ausdrücklich freigegebenen Schreibrechten erfolgen.

## Verwaltung
- Benutzerprofil → Microsoft Graph: „Entra prüfen“ prüft ausschließlich den zugeordneten Benutzer und die primäre SMTP-Adresse. Dazu kann die Entra-Anwendungsberechtigung User.Read.All erforderlich sein. Erfolgreicher Entra-Test ist kein Nachweis der Kalender- oder Teams-Rechte.
- Integrationen → Synchronisationsfälle: falls ein Microsoft-Schreibvorgang unbestätigt blieb, wird die bereits gespeicherte unveränderliche Termin-ID (oder die vom Betreiber ermittelte ID einer unbestätigten Neuanlage) lesend verifiziert. Nur bei übereinstimmender Transaktions-ID und Zuordnung wird der eigene Termin übernommen. Nicht sicher identifizierbare Fälle bleiben gesperrt.
- E-Mail-Versand: editierbare Textvorlagen mit Pflichtplatzhaltern für die unveränderten fachlichen Daten; Versandhistorie; nach sicherer Ablehnung erneuter freigegebener Versand möglich. Unklarer SMTP-Ausgang wird nie erneut gesendet. Verwerfen entfernt verschlüsselte nicht versandte Inhalte.
- Kontakte → Verlauf: Termine, Fragen, Einwilligungen und gespeicherte Teams-Anwesenheit der eindeutigen Kontakt-E-Mail. Keine Zusammenführung bloß ähnlich benannter Personen.

Die automatisierte Regression verwendet ausschließlich synthetische Daten und freigegebene Testdoubles. Die produktive Abnahme des Microsoft-Mandanten, SMTP-Dienstes sowie Backup/Restore der tatsächlichen Kundendaten wird dadurch nicht ersetzt.
