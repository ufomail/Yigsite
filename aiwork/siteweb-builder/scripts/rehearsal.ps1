# siteweb-builder - rehearsal runner (ASCII-only on purpose; see tools/gt-api.ps1 note)
# Purpose: run the FULL call chain against a reachable API root and write every
#          raw response to evidence/. Used to prove "executed" vs "guessed".
# Usage:
#   powershell -ExecutionPolicy Bypass -File rehearsal.ps1 -Base http://127.0.0.1:9099/api -Token mock-token -Site demo -Blueprint blueprint-demo.json -Contents contents-demo.json -Evidence evidence
# Notes:
#   - This script never invents numbers: every field in the audit comes from a
#     response body captured in this run, or is marked null with gate_status=not_run.
#   - Exit code 0 = all gates passed (at whatever evidence level was used);
#     1 = at least one gate failed; 4 = environment unreachable (blocked).

param(
    [Parameter(Mandatory = $true)][string]$Base,
    [string]$Token = "",
    [string]$Site = "demo",
    [string]$Blueprint = "",
    [string]$Contents = "",
    [string]$Evidence = "evidence",
    [string]$EvidenceLevel = "",
    [string]$DeliveryState = ""
)

$ErrorActionPreference = "Stop"
$Base = $Base.TrimEnd('/')
# Default payloads: bundled samples, already dry-run aligned with the real API
# (/sites/apply and /contents/import). Keep this file ASCII-only (see header).
if (-not $Blueprint) {
$bpDefault = Join-Path $PSScriptRoot "blueprint-demo.json"
    if (Test-Path $bpDefault) { $Blueprint = $bpDefault }
}
if (-not $Contents) {
$ctDefault = Join-Path $PSScriptRoot "contents-demo.json"
    if (Test-Path $ctDefault) { $Contents = $ctDefault }
}
if (-not (Test-Path $Evidence)) { New-Item -ItemType Directory -Path $Evidence -Force | Out-Null }
$Headers = @{}
if ($Token) { $Headers["Authorization"] = "Bearer $Token" }

function Invoke-Api {
    param([string]$Method, [string]$Path, [string]$JsonBody, [string]$OutFile)
    $uri = "$Base$Path"
    $req = @{ Method = $Method; Uri = $uri; Headers = $Headers; TimeoutSec = 30; UseBasicParsing = $true }
    if ($JsonBody) {
        $req["ContentType"] = "application/json; charset=utf-8"
        $req["Body"] = [Text.Encoding]::UTF8.GetBytes($JsonBody)
    }
    $raw = ""
    $code = 0
    try {
        $r = Invoke-WebRequest @req
        $code = [int]$r.StatusCode
        $raw = $r.Content
    }
    catch {
        $resp = $_.Exception.Response
        if ($resp) {
            $code = [int]$resp.StatusCode
            $sr = New-Object IO.StreamReader($resp.GetResponseStream())
            $raw = $sr.ReadToEnd()
            $sr.Close()
        }
        else { $raw = $_.Exception.Message }
    }
    if ($OutFile) { [IO.File]::WriteAllText((Join-Path $Evidence $OutFile), $raw, (New-Object Text.UTF8Encoding($false))) }
    $json = $null
    try { $json = $raw | ConvertFrom-Json } catch { $json = $null }
    return [pscustomobject]@{ Code = $code; Raw = $raw; Json = $json }
}

function Test-Url {
    param([string]$Url)
    try {
        $r = Invoke-WebRequest -Uri $Url -UseBasicParsing -TimeoutSec 15
        $title = ""
        if ($r.Content -match "<title>([^<]*)") { $title = $Matches[1] }
        return [pscustomobject]@{ url = $Url; http = [int]$r.StatusCode; title = $title; ok = ([int]$r.StatusCode -eq 200) }
    }
    catch {
        $resp = $_.Exception.Response
        $code = 0
        if ($resp) { $code = [int]$resp.StatusCode }
        return [pscustomobject]@{ url = $Url; http = $code; title = ""; ok = $false }
    }
}

function Envelope-Ok {
    param($Json)
    if (-not $Json) { return $false }
    return ([string]$Json.status -eq "200")
}

$gates = New-Object System.Collections.ArrayList
$add = {
    param($Gate, $Status, $Evidence_)
    [void]$gates.Add([pscustomobject]@{ gate = $Gate; gate_status = $Status; evidence = $Evidence_; at = (Get-Date).ToString("o") })
}

Write-Output "== G_doc: environment handshake"
$docOut = Join-Path $Evidence "env-doctor.json"
$phpBin = "php"
$cliArg = Join-Path $PSScriptRoot "siteapi.php"
# Capture the doctor report from stdout and persist it ourselves: this keeps the
# runner independent of how a host resolves "--out=..." arguments.
$docText = (& $phpBin $cliArg doctor "--base=$Base" "--token=$Token" "--json" 2>&1 | Out-String)
$docJson = $null
try { $docJson = $docText | ConvertFrom-Json } catch { $docJson = $null }
if (-not $docJson) { Write-Output "  ! doctor produced no parsable report:"; Write-Output $docText; exit 4 }
[IO.File]::WriteAllText($docOut, $docText.Trim(), (New-Object Text.UTF8Encoding($false)))
$level = [string]$docJson.env_level
Write-Output ("  env_level=$level evidence_level=" + $docJson.evidence_level + " delivery_state=" + $docJson.delivery_state)
if ($level -eq "E3") {
    Write-Output "  ! API unreachable: write blocked-report.json instead of guessing (SKILL.md 19.5)"
    exit 4
}
if (-not $EvidenceLevel) { $EvidenceLevel = [string]$docJson.evidence_level }
& $add "G_doc" "passed" "env-doctor.json"

if ($Blueprint) {
    Write-Output "== G1: apply dry_run=1"
    $bpRaw = Get-Content $Blueprint -Raw -Encoding UTF8
    $bpObj = $bpRaw | ConvertFrom-Json
    $bpObj.dry_run = 1
    $r = Invoke-Api -Method Post -Path "/sites/apply" -JsonBody ($bpObj | ConvertTo-Json -Depth 30) -OutFile "g1-apply-dryrun.json"
    $ok = (Envelope-Ok $r.Json) -and (@($r.Json.data.errors).Count -eq 0)
    if ($r.Json -and $r.Json.data) {
        Write-Output ("  dry_run=" + $r.Json.data.dry_run + " errors=" + @($r.Json.data.errors).Count + " status=" + $r.Json.status)
    }
    & $add "G1_blueprint_dryrun" $(if ($ok) { "passed" } else { "failed" }) "g1-apply-dryrun.json"
    if (-not $ok) { Write-Output "  ! dry_run failed: read g1-apply-dryrun.json (do NOT apply with dry_run=0)" }

    if ($ok) {
        Write-Output "== G2: apply dry_run=0"
        $bpObj.dry_run = 0
        $r2 = Invoke-Api -Method Post -Path "/sites/apply" -JsonBody ($bpObj | ConvertTo-Json -Depth 30) -OutFile "g2-apply.json"
        $ok2 = (Envelope-Ok $r2.Json) -and (@($r2.Json.data.errors).Count -eq 0)
        & $add "G2_apply" $(if ($ok2) { "passed" } else { "failed" }) "g2-apply.json"
        Write-Output ("  status=" + $r2.Json.status + " errors=" + @($r2.Json.data.errors).Count)
    }
}

Write-Output "== G2.5: site health (the only source of score/level)"
$h = Invoke-Api -Method Get -Path ("/sites/$Site/health") -OutFile "health.json"
$healthOk = Envelope-Ok $h.Json
if ($healthOk) {
    Write-Output ("  level=" + $h.Json.data.level + " score=" + $h.Json.data.score + " issues=" + @($h.Json.data.issues).Count)
}
& $add "G2.5_health" $(if ($healthOk) { "passed" } else { "failed" }) "health.json"

if ($Contents) {
    Write-Output "== G2.6: contents import (dry_run then real)"
    $cRaw = Get-Content $Contents -Raw -Encoding UTF8
    $cObj = $cRaw | ConvertFrom-Json
    $cObj.dry_run = 1
    $d = Invoke-Api -Method Post -Path ("/sites/$Site/contents/import") -JsonBody ($cObj | ConvertTo-Json -Depth 30) -OutFile "g26-import-dryrun.json"
    # Real contract: data.summary { created, updated, skipped, failed }
    $drySummary = $d.Json.data.summary
    $dryOk = (Envelope-Ok $d.Json) -and ([int]$drySummary.failed -eq 0)
    Write-Output ("  dry_run created=" + $drySummary.created + " updated=" + $drySummary.updated + " failed=" + $drySummary.failed)
    & $add "G2.6_import_dryrun" $(if ($dryOk) { "passed" } else { "failed" }) "g26-import-dryrun.json"
    $importSummary = $null
    if ($dryOk) {
        $cObj.dry_run = 0
        $i = Invoke-Api -Method Post -Path ("/sites/$Site/contents/import") -JsonBody ($cObj | ConvertTo-Json -Depth 30) -OutFile "g26-import.json"
        $importSummary = $i.Json.data.summary
        $impOk = (Envelope-Ok $i.Json) -and ([int]$importSummary.failed -eq 0)
        Write-Output ("  imported created=" + $importSummary.created + " updated=" + $importSummary.updated + " failed=" + $importSummary.failed)
        & $add "G2.6_import" $(if ($impOk) { "passed" } else { "failed" }) "g26-import.json"
    }
}

Write-Output "== G3: schedule queue (pending count comes from response only)"
$s = Invoke-Api -Method Get -Path ("/sites/$Site/schedule") -OutFile "schedule.json"
$schOk = Envelope-Ok $s.Json
if ($schOk) {
    Write-Output ("  counts.pending=" + $s.Json.data.counts.pending + " counts.due=" + $s.Json.data.counts.due)
}
& $add "G3_schedule_read" $(if ($schOk) { "passed" } else { "failed" }) "schedule.json"

Write-Output "== G4: publish + acceptance URLs"
$p = Invoke-Api -Method Post -Path ("/sites/$Site/publish") -OutFile "g4-publish.json"
$pubOk = Envelope-Ok $p.Json
if ($p.Json -and $p.Json.data) {
    Write-Output ("  published_at=" + $p.Json.data.published_at + " pages=" + $p.Json.data.pages + " contents=" + $p.Json.data.contents)
}
else { Write-Output ("  publish status=" + $p.Raw) }
& $add "G4_publish" $(if ($pubOk) { "passed" } else { "failed" }) "g4-publish.json"

# acceptance URLs: derive base origin from the API root (strip trailing /api)
$origin = $Base -replace '/api$', ''
$urls = @(
    "$origin/",
    "$origin/p/home",
    "$origin/p/about",
    "$origin/c/why-static-site",
    "$origin/c/case-demo",
    "$origin/c/product-demo",
    "$origin/?site=$Site"
)
$acc = @()
foreach ($u in $urls) { $acc += (Test-Url $u) }
$acc | ConvertTo-Json -Depth 5 | ForEach-Object { [IO.File]::WriteAllText((Join-Path $Evidence "acceptance.json"), $_, (New-Object Text.UTF8Encoding($false))) }
$bad = @($acc | Where-Object { -not $_.ok })
foreach ($a in $acc) {
    $safeTitle = ($a.title -replace '[^\x20-\x7E]', '?')
    Write-Output ("  [" + $(if ($a.ok) { "200" } else { [string]$a.http }) + "] " + $a.url + "  " + $safeTitle)
}
& $add "G4_acceptance" $(if ($bad.Count -eq 0) { "passed" } else { "failed" }) "acceptance.json"

# ---- audit: every gate_status is derived from a captured response ----
$failedGates = @($gates | Where-Object { $_.gate_status -eq "failed" } | ForEach-Object { $_.gate })
$notRunGates = @($gates | Where-Object { $_.gate_status -eq "not_run" } | ForEach-Object { $_.gate })
$audit = [pscustomobject]@{
    schema          = 1
    generated_at    = (Get-Date).ToString("o")
    api_base        = $Base
    site            = $Site
    evidence_level  = $EvidenceLevel
    delivery_state  = $(if ($DeliveryState) { $DeliveryState } else { "rehearsal" })
    env_level       = $level
    gates           = @($gates)
    health          = $(if ($healthOk) { $h.Json.data } else { $null })
    import_summary  = $importSummary
    schedule_counts = $(if ($schOk) { $s.Json.data.counts } else { $null })
    publish_receipt = $(if ($pubOk) { $p.Json.data } else { $null })
    acceptance      = @($acc)
    failed_gates    = $failedGates
    not_run_gates   = $notRunGates
}
$audit | ConvertTo-Json -Depth 12 | ForEach-Object { [IO.File]::WriteAllText((Join-Path $Evidence "rehearsal-audit.json"), $_, (New-Object Text.UTF8Encoding($false))) }

Write-Output ""
Write-Output ("== audit written: " + (Join-Path $Evidence "rehearsal-audit.json"))
Write-Output ("   evidence_level=" + $EvidenceLevel + " delivery_state=" + $(if ($DeliveryState) { $DeliveryState } else { "rehearsal" }))
if ($audit.failed_gates.Count -gt 0) {
    Write-Output ("   failed gates: " + ($audit.failed_gates -join ","))
    exit 1
}
exit 0
