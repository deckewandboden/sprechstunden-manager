$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot
$storage = Join-Path (Split-Path -Parent $PSScriptRoot) 'storage'
foreach ($name in @('config.json','config.pending.json','setup.key')) {
  if (Test-Path -LiteralPath (Join-Path $storage $name)) { throw "Einrichtung oder Schlüssel existiert bereits ($name)." }
}
$bytes = New-Object byte[] 32
$rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
$key = -join ($bytes | ForEach-Object { $_.ToString('x2') })
$path = Join-Path $storage 'setup.key'
$stream = New-Object IO.FileStream($path,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write)
try { $data = [Text.Encoding]::ASCII.GetBytes($key); $stream.Write($data,0,$data.Length) } finally { $stream.Dispose() }
Write-Host 'Installationsschlüssel (nur lokal speichern):'
Write-Host $key
