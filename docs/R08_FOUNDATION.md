# R08.01 – Grundgerüst

DocumentRoot ausschließlich auf `public/` setzen. `app/` und `private/` müssen außerhalb des öffentlich erreichbaren Verzeichnisses liegen. PHP 8.2 ist vorläufige Mindestversion; Hosting-Kompatibilität noch prüfen. Keine produktive Installation: Frontcontroller liefert absichtlich HTTP 503. Datenbankadapter verwendet PDO mit nativen Prepared Statements. Installer, Schema, Authentifizierung und Design folgen. Syntax-, Integrations- und Regressionstests noch offen.
