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
# Stanje je običan rječnik: Add-Member nad hashtable se u PowerShellu 5.1 ne snimi u JSON.
$state = @{ sequence = 0; watermarks = @{}; lists = @{} }
if (Test-Path $statePath) {
    $saved = Get-Content -Raw -Encoding UTF8 $statePath | ConvertFrom-Json
    $state.sequence = [int]$saved.sequence
    foreach ($p in $saved.watermarks.PSObject.Properties) { $state.watermarks[$p.Name] = [string]$p.Value }
    if ($saved.lists) { foreach ($p in $saved.lists.PSObject.Properties) { $state.lists[$p.Name] = [string]$p.Value } }
}
$batchSize = if ($cfg.batch_size) { [int]$cfg.batch_size } else { 500 }
$overlap = if ($null -ne $cfg.overlap_minutes) { [int]$cfg.overlap_minutes } else { 10 }
$dateFormat = 'yyyy-MM-ddTHH:mm:ss.fff'
$inv = [Globalization.CultureInfo]::InvariantCulture
[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
$logPath = Join-Path $PSScriptRoot 'connector.log'

function Write-Log([string]$msg) {
    if ((Test-Path $logPath) -and (Get-Item $logPath).Length -gt 5MB) { Move-Item $logPath "$logPath.1" -Force }
    $line = "{0:yyyy-MM-dd HH:mm:ss} {1}" -f (Get-Date), $msg
    Add-Content -Path $logPath -Value $line -Encoding UTF8
    Write-Host $line
}

# Zakazani zadatak nema prozor: bez ovoga se greška nigdje ne bi vidjela.
trap { Write-Log "GREŠKA: $($_.Exception.Message)"; exit 1 }

function Get-Rows([string]$sql, [hashtable]$params) {
    $conn = New-Object System.Data.SqlClient.SqlConnection $cfg.sql.connection_string
    $conn.Open()
    try {
        $cmd = $conn.CreateCommand()
        $cmd.CommandText = $sql
        $cmd.CommandTimeout = 120
        foreach ($k in $params.Keys) {
            if ($params[$k] -is [datetime]) { $cmd.Parameters.Add($k, [Data.SqlDbType]::DateTime2).Value = $params[$k] }
            else { $cmd.Parameters.Add($k, [Data.SqlDbType]::NVarChar, 200).Value = [string]$params[$k] }
        }
        $reader = $cmd.ExecuteReader()
        $rows = @()
        while ($reader.Read()) {
            $row = [ordered]@{}
            for ($i = 0; $i -lt $reader.FieldCount; $i++) {
                $v = $reader.GetValue($i)
                if ($v -is [System.DBNull]) { continue }   # nepoznato se izostavlja, ne šalje se nula
                if ($v -is [datetime]) { $v = $v.ToString($dateFormat, $inv) }
                if ($v -is [byte[]]) { $v = '0x' + [BitConverter]::ToString($v).Replace('-', '') }
                if ($v -is [decimal] -or $v -is [double]) { $v = ([decimal]$v).ToString([Globalization.CultureInfo]::InvariantCulture) }
                $row[$reader.GetName($i)] = $v
            }
            $rows += [pscustomobject]$row
        }
        return $rows
    } finally { $conn.Close() }
}

function Save-State {
    # Prvo u pomoćni fajl, da prekid usred pisanja ne ostavi pokvareno stanje.
    $tmp = "$statePath.tmp"
    $state | ConvertTo-Json -Depth 5 | Out-File $tmp -Encoding UTF8
    Move-Item -Path $tmp -Destination $statePath -Force
}

function Send-Package($records, $fullList) {
    $sequence = [int]$state.sequence + 1
    $package = [ordered]@{
        source       = $cfg.source
        package_id   = ('{0:yyyyMMddTHHmmssZ}-{1:D6}' -f (Get-Date).ToUniversalTime(), $sequence)
        sequence     = $sequence
        generated_at = (Get-Date).ToString('o')
        records      = @($records | Where-Object { $null -ne $_ })
    }
    if ($fullList) { $package['full_list'] = $fullList }
    $body = $package | ConvertTo-Json -Depth 8 -Compress
    if ($DryRun) {
        $body | Out-File (Join-Path $PSScriptRoot 'last-package.json') -Encoding UTF8
        Write-Log "DryRun: paket sa $($package.records.Count) zapisa nije poslat."
        return
    }
    $ts = (Get-Date).ToUniversalTime().ToString('o')
    $nonce = [guid]::NewGuid().ToString('N')
    $hmac = New-Object System.Security.Cryptography.HMACSHA256 (, [Text.Encoding]::UTF8.GetBytes($cfg.secret))
    $sig = ([BitConverter]::ToString($hmac.ComputeHash([Text.Encoding]::UTF8.GetBytes("$ts`n$nonce`n$body")))).Replace('-', '').ToLower()
    $resp = Invoke-RestMethod -Method Post -Uri "$($cfg.api_base)/api/v1/erp/$($cfg.source)/packages" -ContentType 'application/json; charset=utf-8' `
        -Headers @{ 'X-Wings-Signature' = $sig; 'X-Wings-Nonce' = $nonce; 'X-Wings-Timestamp' = $ts } -Body ([Text.Encoding]::UTF8.GetBytes($body))
    # Samo izričita potvrda prijema pomjera stanje; stranica održavanja ili greška hostinga s kodom 200 nije prijem.
    if ($resp.status -notin @('applied', 'duplicate')) { throw 'Server nije potvrdio prijem paketa. Stanje nije pomjereno, isti zapisi idu ponovo u sljedećem pokretanju.' }
    Write-Log "Poslato: $($resp.status), novih $($resp.new_records), poznatih $($resp.skipped_records)"
    $state.sequence = $sequence
}

foreach ($ent in $cfg.entities) {
    # Počinje malo unazad: dokument koji se snimao dok je trajalo prošlo čitanje ne smije se preskočiti.
    $wm = [datetime]'1900-01-01'
    if ($state.watermarks[$ent.name]) { $wm = [datetime]::Parse($state.watermarks[$ent.name], $inv).AddMinutes(-$overlap) }
    $lastId = ''
    $total = 0
    $mod = "CAST($($ent.modified_column) AS datetime2(3))"
    $id = "CAST($($ent.id_column) AS nvarchar(200))"
    while ($true) {
        # Redoslijed po vremenu pa po ID-u: više zapisa s istim vremenom se ne gubi na granici paketa.
        $sql = "SELECT TOP ($batchSize) * FROM $($ent.view) WHERE $mod > @wm OR ($mod = @wm AND $id > @id) ORDER BY $mod, $id"
        $rows = @(Get-Rows $sql @{ '@wm' = $wm; '@id' = $lastId } | Where-Object { $null -ne $_ })
        if ($rows.Count -eq 0) { break }
        $records = @()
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
        }
        Send-Package $records
        $total += $rows.Count
        if ($DryRun) { break }
        $last = $rows[$rows.Count - 1]
        $wm = [datetime]::Parse($last.($ent.modified_column), $inv)
        $lastId = [string]$last.($ent.id_column)
        $state.watermarks[$ent.name] = $wm.ToString($dateFormat, $inv)
        Save-State # poslije svakog paketa: prekid veze nastavlja odavde
        if ($rows.Count -lt $batchSize) { break }
    }
    Write-Log "$($ent.name): pročitano $total zapisa"

    # Povremeno ide i spisak svih ID-eva, jer se obrisan dokument u izmjenama ne vidi.
    if ($ent.full_list_minutes -and -not $DryRun) {
        $due = $true
        if ($state.lists[$ent.name]) { $due = [datetime]::Parse($state.lists[$ent.name], $inv).AddMinutes([int]$ent.full_list_minutes) -le (Get-Date) }
        if ($due) {
            $started = Get-Date
            $ids = @(Get-Rows "SELECT $id AS lista_id FROM $($ent.view)" @{} | Where-Object { $null -ne $_ } | ForEach-Object { [string]$_.lista_id })
            Send-Package @() ([ordered]@{ entity = $ent.name; ids = $ids })
            $state.lists[$ent.name] = $started.ToString($dateFormat, $inv)
            Save-State
            Write-Log "$($ent.name): poslat spisak od $($ids.Count) ID-eva"
        }
    }
}
