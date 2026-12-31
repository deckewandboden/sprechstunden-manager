[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$ZipPath,
    [Parameter(Mandatory=$true)][string]$Destination,
    [switch]$ExistingInstallation
)
$ErrorActionPreference = 'Stop'
if (-not (Test-Path -LiteralPath $ZipPath -PathType Leaf)) { throw "ZIP nicht gefunden." }
if (Test-Path -LiteralPath $Destination) { throw "Ziel existiert bereits. Bitte einen neuen Ordner verwenden." }
Add-Type -AssemblyName System.IO.Compression.FileSystem
$archive = [System.IO.Compression.ZipFile]::OpenRead((Resolve-Path -LiteralPath $ZipPath).Path)
try {
    foreach ($entry in $archive.Entries) {
        $path = $entry.FullName.Replace('\','/')
        if ($path.StartsWith('/') -or $path -match '(^|/)\.\.(/|$)' -or $path -match ':' -or $path -match '(?i)^private/(config\.json|setup\.key|mfa\.key)$') { throw "Unsicherer ZIP-Eintrag." }
    }
} finally { $archive.Dispose() }
Expand-Archive -LiteralPath $ZipPath -DestinationPath $Destination
foreach ($required in @('public\index.php','app\bootstrap.php','database\migrations\001_core.sql','private\.htaccess','bin\update.php')) {
    if (-not (Test-Path -LiteralPath (Join-Path $Destination $required) -PathType Leaf)) { throw "Release unvollstaendig: $required" }
}
if ($ExistingInstallation) {
    Get-FileHash -LiteralPath $ZipPath -Algorithm SHA256 | Format-List
    Write-Host "Update vorbereitet. Kein setup.key erzeugt. Bestehende private/config.json, mfa.key und uploads nach Sicherung uebernehmen."
    Write-Host "Anleitung: docs/BESTANDSDATENBANK.md. Kein Serverzugriff und keine Datenbankaenderung."
    return
}
$bytes = New-Object byte[] 32
$rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
$key = ([System.BitConverter]::ToString($bytes)).Replace('-','').ToLowerInvariant()
$secret = Join-Path (Resolve-Path -LiteralPath $Destination).Path 'private\setup.key'
[System.IO.File]::WriteAllText($secret,$key,(New-Object System.Text.UTF8Encoding($false)))
Get-FileHash -LiteralPath $ZipPath -Algorithm SHA256 | Format-List
Write-Host "Staging-Dateien vorbereitet. Upload ausschliesslich per SFTP; DocumentRoot auf public setzen."
Write-Host "Setup-Schluessel liegt in private\setup.key. Datei nicht oeffentlich teilen, nach Installation lokal entfernen."
Write-Host "Es wurde nichts auf einen Server hochgeladen."
