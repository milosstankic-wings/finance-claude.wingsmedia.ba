<#
.SYNOPSIS
  Wings Finance: PANTHEON konektor. Čita odobrene SQL poglede (shema wf) samo za čitanje i šalje potpisane
  inkrementalne pakete na Wings Finance API. Radi kao zakazani zadatak na Windows računaru u lokalnoj mreži.
  Bez instalacije: koristi ugrađeni .NET SqlClient. Ništa ne piše u PANTHEON.

.NOTES
  Konfiguracija: connector/config.json (kopiraj config.example.json). Tajna i lozinka nikad u chat ni u git.
  Stanje (posljednja verzija po entitetu) čuva se u state.json pored skripte.
#>
param(
    [string]$ConfigPath = (Join-Path $PSScriptRoot 'config.json'),
    [switch]$DryRun
)

$ErrorActionPreference = 'Stop'
$cfg = Get-Content -Raw -Encoding UTF8 $ConfigPath | ConvertFrom-Json
$statePath = Join-Path $PSScriptRoot 'state.json'
$state = if (Test-Path $statePath) { Get-Content -Raw -Encoding UTF8 $statePath | ConvertFrom-Json } else { [pscustomobject]@{ sequence = 0; watermarks = @{} } }
$logPath = Join-Path $PSScriptRoot 'connector.log'

function Write-Log([string]$msg) {
    $line = "{0:yyyy-MM-dd HH:mm:ss} {1}" -f (Get-Date), $msg
    Add-Content -Path $logPath -Value $line -Encoding UTF8
    Write-Host $line
}

function Get-Rows([string]$sql, [hashtable]$params) {
    $conn = New-Object System.Data.SqlClient.SqlConnection $cfg.sql.connection_string
    $conn.Open()
    try {
        $cmd = $conn.CreateCommand()
        $cmd.CommandText = $sql
        $cmd.CommandTimeout = 120
        foreach ($k in $params.Keys) { [void]$cmd.Parameters.AddWithValue($k, $params[$k]) }
        $reader = $cmd.ExecuteReader()
        $rows = @()
        while ($reader.Read()) {
            $row = [ordered]@{}
            for ($i = 0; $i -lt $reader.FieldCount; $i++) {
                $v = $reader.GetValue($i)
                if ($v -is [System.DBNull]) { continue }   # nepoznato se izostavlja, ne šalje se nula
                if ($v -is [datetime]) { $v = $v.ToString('yyyy-MM-ddTHH:mm:ss') }
                if ($v -is [byte[]]) { $v = '0x' + [BitConverter]::ToString($v).Replace('-', '') }
                if ($v -is [decimal] -or $v -is [double]) { $v = ([decimal]$v).ToString([Globalization.CultureInfo]::InvariantCulture) }
                $row[$reader.GetName($i)] = $v
            }
            $rows += [pscustomobject]$row
        }
        return $rows
    } finally { $conn.Close() }
}

$records = @()
$newWatermarks = @{}
foreach ($ent in $cfg.entities) {
    $wm = $state.watermarks.($ent.name)
    if (-not $wm) { $wm = '1900-01-01T00:00:00' }
    $sql = "SELECT TOP ($($cfg.batch_size)) * FROM $($ent.view) WHERE $($ent.modified_column) > @wm ORDER BY $($ent.modified_column)"
    $rows = Get-Rows $sql @{ '@wm' = [datetime]$wm }
    Write-Log "$($ent.name): $($rows.Count) promijenjenih zapisa od $wm"
    foreach ($r in $rows) {
        $payload = [ordered]@{}
        foreach ($p in $r.PSObject.Properties) {
            if ($p.Name -in @($ent.id_column, $ent.modified_column, $ent.version_column)) { continue }
            $payload[$p.Name] = $p.Value
        }
        $rec = [ordered]@{
            entity      = $ent.name
            source_id   = [string]$r.($ent.id_column)
            modified_at = $r.($ent.modified_column)
            payload     = $payload
        }
        if ($ent.version_column -and $r.($ent.version_column)) { $rec['source_version'] = [string]$r.($ent.version_column) }
        $records += [pscustomobject]$rec
        $newWatermarks[$ent.name] = $r.($ent.modified_column)
    }
}

if ($records.Count -eq 0) { Write-Log 'Nema promjena.'; exit 0 }

$sequence = [int]$state.sequence + 1
$package = [ordered]@{
    source       = $cfg.source
    package_id   = ('{0:yyyyMMddTHHmmssZ}-{1:D6}' -f (Get-Date).ToUniversalTime(), $sequence)
    sequence     = $sequence
    generated_at = (Get-Date).ToString('o')
    records      = $records
}
$body = $package | ConvertTo-Json -Depth 8 -Compress
$ts = (Get-Date).ToUniversalTime().ToString('o')
$nonce = [guid]::NewGuid().ToString('N')
$hmac = New-Object System.Security.Cryptography.HMACSHA256 ([Text.Encoding]::UTF8.GetBytes($cfg.secret))
$sig = ([BitConverter]::ToString($hmac.ComputeHash([Text.Encoding]::UTF8.GetBytes("$ts`n$nonce`n$body")))).Replace('-', '').ToLower()

if ($DryRun) { Write-Log "DryRun: paket $($package.package_id) sa $($records.Count) zapisa nije poslat."; $body | Out-File (Join-Path $PSScriptRoot 'last-package.json') -Encoding UTF8; exit 0 }

$resp = Invoke-RestMethod -Method Post -Uri "$($cfg.api_base)/api/v1/erp/$($cfg.source)/packages" -ContentType 'application/json; charset=utf-8' `
    -Headers @{ 'X-Wings-Signature' = $sig; 'X-Wings-Nonce' = $nonce; 'X-Wings-Timestamp' = $ts } -Body ([Text.Encoding]::UTF8.GetBytes($body))
Write-Log "Poslato: $($resp.status), novih $($resp.new_records), poznatih $($resp.skipped_records)"

$state.sequence = $sequence
foreach ($k in $newWatermarks.Keys) { $state.watermarks | Add-Member -NotePropertyName $k -NotePropertyValue $newWatermarks[$k] -Force }
$state | ConvertTo-Json -Depth 5 | Out-File $statePath -Encoding UTF8
