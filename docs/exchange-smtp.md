# Exchange Online über SMTP mit OAuth 2.0

Option für ein zentrales Versandpostfach im Microsoft-365-Geschäftsmandanten. Der Versanddienst verwendet Anwendungsberechtigungen und benötigt keine Graph-Kalenderverbindung. Es gibt keinen persönlichen Login. Vorhandene Passwortkonfigurationen bleiben unverändert.

## Einrichtung im Testmandanten

1. Eine separate Entra-Anwendung für den Versand registrieren. Die Anwendungsberechtigung SMTP.SendAsApp unter Office 365 Exchange Online einrichten und durch die Administration bestätigen lassen.
2. Den Dienstprinzipal der Anwendung in Exchange Online registrieren. Die Objekt-ID aus Unternehmensanwendungen verwenden. Die Berechtigungen für das vorgesehene Absenderpostfach einschließlich Senden als prüfen. SMTP AUTH für das Testpostfach muss gemäß Mandantenrichtlinie nutzbar sein.
3. Die private Betreiberkonfiguration sichern. Nur den Abschnitt smtp_test im bestehenden JSON ergänzen. Das Beispiel ist deaktiviert. Platzhalter ersetzen, den Schlüssel ausschließlich in der geschützten privaten Konfiguration speichern und keine Passwörter zusätzlich eintragen. PHP benötigt cURL und ausgehendes HTTPS sowie STARTTLS über Port 587.

```json
{
  "smtp_test": {
    "enabled": false,
    "auth": "exchange_app",
    "host": "smtp.office365.com",
    "port": 587,
    "username": "absender@example.invalid",
    "sender": "absender@example.invalid",
    "test_recipient": "test@example.invalid",
    "tenant_id": "<Mandanten-ID>",
    "client_id": "<Anwendungs-ID>",
    "client_secret": "<Geheimer Wert>"
  }
}
```

4. Erst bei genehmigtem Testversand im Modus staging enabled auf true setzen. Der synthetische SMTP-Test erfordert eine zusätzliche explizite Freigabe. Unter smtp_delivery gelten dieselben Felder. Für die Verarbeitung der Warteschlange muss zusätzlich live_approved ausdrücklich true sein. In staging ist nur der Testempfänger zugelassen. Vor Freigabe wartende Nachrichten prüfen.
5. Die Anzeige unter E-Mail-Versand beschreibt ausschließlich die Konfiguration. Ein echter Versandtest und die Kontrolle im Zielpostfach stehen separat an. Bei fehlender XOAUTH2-Unterstützung erfolgt kein Rückfall auf Passwortanmeldung.

[Microsoft-Anleitung für Exchange OAuth und Dienstprinzipale](https://learn.microsoft.com/en-us/exchange/client-developer/legacy-protocols/how-to-authenticate-an-imap-pop-smtp-application-by-using-oauth)
