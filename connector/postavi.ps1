<#
.SYNOPSIS
  Postavlja Wings Finance konektor na server koji vidi PANTHEON bazu. Pokreće se jednom, kao administrator.
  Kopira program u C:\wings\connector, pita za adresu, tajnu i lozinku, provjeri čitanje i napravi zakazani zadatak na 5 minuta.
  U PANTHEON ništa ne piše. Uklanjanje: Unregister-ScheduledTask 'Wings Finance konektor' i brisanje foldera.
#>
param(
    [string]$Target = 'C:\wings\connector',
    [string]$TaskName = 'Wings Finance konektor',
    [int]$Minutes = 5
)
$ErrorActionPreference = 'Stop'

$me = New-Object Security.Principal.WindowsPrincipal ([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $me.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Pokreni PowerShell desnim klikom, Run as administrator.' }

function Read-Secret([string]$label) {
    $p = [Runtime.InteropServices.Marshal]::SecureStringToBSTR((Read-Host $label -AsSecureString))
    try { return [Runtime.InteropServices.Marshal]::PtrToStringBSTR($p).Trim() } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($p) }
}

$api = (Read-Host 'Adresa aplikacije (npr. https://novac.wingsmedia.ba)').Trim().TrimEnd('/')
if ($api -notmatch '^https://[^/\s]+$') { throw 'Adresa mora početi sa https:// i biti bez dodatka iza domene.' }
$sqlServer = (Read-Host 'SQL server [SERVER\DATALAB]').Trim()
if (-not $sqlServer) { $sqlServer = 'SERVER\DATALAB' }
$secret = Read-Secret 'Tajna iz aplikacije (ne vidi se dok je lijepiš)'
if ($secret.Length -lt 32) { throw 'Tajna je prekratka. Kopiraj cijeli red koji je ispisala komanda erp:source.' }
$password = Read-Secret 'Lozinka korisnika wings_finance_ro'

$cs = New-Object System.Data.SqlClient.SqlConnectionStringBuilder
$cs['Data Source'] = $sqlServer; $cs['Initial Catalog'] = 'WINGSMEDIA'; $cs['User ID'] = 'wings_finance_ro'; $cs['Password'] = $password
$cs['Encrypt'] = $true; $cs['TrustServerCertificate'] = $true

# Prvo provjera čitanja: dok ona ne prođe, ništa se ne postavlja.
$conn = New-Object System.Data.SqlClient.SqlConnection $cs.ConnectionString
$conn.Open()
try {
    $cmd = $conn.CreateCommand()
    $cmd.CommandText = "SELECT CONCAT((SELECT COUNT(*) FROM wf.partneri), ' partnera, ', (SELECT COUNT(*) FROM wf.izlazne_fakture), ' faktura')"
    Write-Host "Čitanje radi: $($cmd.ExecuteScalar())"
} finally { $conn.Close() }

New-Item -ItemType Directory -Force $Target | Out-Null
# Samo administratori i sistem: u config.json su tajne, a zadatak radi pod sistemskim nalogom.
& icacls $Target /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'Prava na folderu nisu podešena, pa se tajne ne upisuju.' }
$script = Join-Path $Target 'pantheon-connector.ps1'
Copy-Item (Join-Path $PSScriptRoot 'pantheon-connector.ps1') $script -Force

$config = Get-Content -Raw -Encoding UTF8 (Join-Path $PSScriptRoot 'config.example.json') | ConvertFrom-Json
$config.api_base = $api
$config.secret = $secret
$config.sql.connection_string = $cs.ConnectionString
$config | ConvertTo-Json -Depth 5 | Out-File (Join-Path $Target 'config.json') -Encoding UTF8

Write-Host 'Prvo slanje, može trajati nekoliko minuta...'
& powershell.exe -NoProfile -ExecutionPolicy Bypass -File $script
if ($LASTEXITCODE -ne 0) { throw "Prvo slanje nije uspjelo. Razlog je u $Target\connector.log. Zadatak nije napravljen." }

$action = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$script`"" -WorkingDirectory $Target
$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes($Minutes) -RepetitionInterval (New-TimeSpan -Minutes $Minutes) -RepetitionDuration (New-TimeSpan -Days 3650)
$settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Hours 1)
Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger $trigger -Settings $settings -User 'SYSTEM' -RunLevel Highest -Force | Out-Null
Write-Host "Gotovo. Podaci idu svakih $Minutes minuta. Dnevnik: $Target\connector.log"
