# siteweb-builder - API client for Windows (login / request / smoke / doctor / can / check / upload)
# Usage:
#   powershell -ExecutionPolicy Bypass -File tools\gt-api.ps1 smoke
#   powershell -ExecutionPolicy Bypass -File tools\gt-api.ps1 doctor
#   powershell -ExecutionPolicy Bypass -File tools\gt-api.ps1 can <site> <action>
#   powershell -ExecutionPolicy Bypass -File tools\gt-api.ps1 check .\blueprint.json
#   powershell -ExecutionPolicy Bypass -File tools\gt-api.ps1 upload <site> <file>
# NOTE: this file is intentionally ASCII-only. Windows PowerShell 5.1 reads a
# BOM-less UTF-8 script as ANSI and would corrupt Chinese text; adding a BOM is
# forbidden by the project encoding rule. Keep comments/messages in English.
param(
    [Parameter(Position = 0)][string]$Command = "smoke",
    [Parameter(Position = 1)][string]$Arg1,
    [Parameter(Position = 2)][string]$Arg2
)

$ErrorActionPreference = "Stop"

# Optional config file: key=value lines (no password inside)
if ($env:GT_API_CONFIG) {
    if (-not (Test-Path $env:GT_API_CONFIG)) { throw "GT_API_CONFIG not found: $($env:GT_API_CONFIG)" }
    foreach ($line in Get-Content -LiteralPath $env:GT_API_CONFIG) {
        $t = $line.Trim()
        if (-not $t -or $t.StartsWith("#")) { continue }
        $i = $t.IndexOf("=")
        if ($i -lt 1) { continue }
        $k = $t.Substring(0, $i).Trim()
        $v = $t.Substring($i + 1).Trim()
        if ($k -and -not [Environment]::GetEnvironmentVariable($k)) {
            [Environment]::SetEnvironmentVariable($k, $v, "Process")
        }
    }
}

if ($Command.ToLower() -eq "onboard") {
    Write-Output "No API base or account yet? Choose one onboarding path:"
    Write-Output "A. Local install (Yigsite open-source single site; PHP 8.3+ required):"
    Write-Output "   - Download/clone: https://github.com/ufomail/Yigsite"
    Write-Output "   - Install guide: https://yigsite.cn/p/install"
    Write-Output "   - Start: php think run -p 9000"
    Write-Output "   - Admin: http://localhost:9000/admin/Login/index ; API base: http://localhost:9000/api"
    Write-Output "B. Hosted signup (no server needed):"
    Write-Output "   - Overseas: https://platform.mostui.com/signup"
    Write-Output "   - Mainland China (ICP): https://q0p.top/signup"
    Write-Output "   - After signup use https://<your-site>/api ; free/lite plans must claim API trial or upgrade in the site admin"
    Write-Output "C. Existing gtsites / AIwork site group: ask the platform for API base and account"
    Write-Output "Then: `$env:GT_API_BASE='...'; `$env:GT_API_USER='...'; `$env:GT_API_PASS='...'; .\gt-api.ps1 doctor"
    return
}

if (-not $env:GT_API_BASE) { throw "GT_API_BASE is not set. Example: `$env:GT_API_BASE='https://your-domain/api'; run 'gt-api.ps1 onboard' if you have no site yet" }
$Base = $env:GT_API_BASE.TrimEnd('/')
$TokenFile = if ($env:GT_API_TOKEN_FILE) { $env:GT_API_TOKEN_FILE } else { ".\.gt-api-token" }

function Invoke-GtLogin {
    if (-not $env:GT_API_USER) { throw "GT_API_USER is not set." }
    if (-not $env:GT_API_PASS) { throw "GT_API_PASS is not set." }
    $json = @{ username = $env:GT_API_USER; password = $env:GT_API_PASS } | ConvertTo-Json -Compress
    $bytes = [Text.Encoding]::UTF8.GetBytes($json)
    $resp = Invoke-RestMethod -Method Post -Uri "$Base/auth/login" -ContentType "application/json" -Body $bytes
    $tok = $resp.data.token
    if (-not $tok) { throw "Login failed: $($resp | ConvertTo-Json -Compress -Depth 6)" }
    [IO.File]::WriteAllText((Join-Path (Get-Location) $TokenFile), $tok, (New-Object Text.UTF8Encoding($false)))
    return $tok
}

function Get-GtToken {
    if (Test-Path $TokenFile) {
        $t = Get-Content -LiteralPath $TokenFile -Raw
        if ($t) {
            $t = $t.Trim()
            if ($t) { return $t }
        }
    }
    return (Invoke-GtLogin)
}

function Invoke-GtRequest {
    param([string]$Method, [string]$Uri, [string]$Json)
    $tok = Get-GtToken
    $headers = @{ Authorization = "Bearer $tok" }
    if ($Json) {
        $bytes = [Text.Encoding]::UTF8.GetBytes($Json)
        return Invoke-RestMethod -Method $Method -Uri $Uri -Headers $headers -ContentType "application/json" -Body $bytes
    }
    return Invoke-RestMethod -Method $Method -Uri $Uri -Headers $headers
}

function Get-GtJson {
    param([string]$Uri)
    $tok = Get-GtToken
    return Invoke-RestMethod -Method Get -Uri $Uri -Headers @{ Authorization = "Bearer $tok" }
}

switch ($Command.ToLower()) {
    "login" {
        $t = Invoke-GtLogin
        Write-Output $t
    }
    "get" {
        if (-not $Arg1) { throw "Usage: gt-api.ps1 get <path>" }
        Invoke-GtRequest -Method Get -Uri "$Base$Arg1" | ConvertTo-Json -Depth 8
    }
    "post" {
        if (-not $Arg1) { throw "Usage: gt-api.ps1 post <path> '<json>'" }
        Invoke-GtRequest -Method Post -Uri "$Base$Arg1" -Json $Arg2 | ConvertTo-Json -Depth 8
    }
    "upload" {
        if (-not $Arg1 -or -not $Arg2) { throw "Usage: gt-api.ps1 upload <site> <file>" }
        if (-not (Test-Path $Arg2)) { throw "File not found: $Arg2" }
        $tok = Get-GtToken
        $form = @{ file = Get-Item -LiteralPath $Arg2 }
        Invoke-RestMethod -Method Post -Uri "$Base/upload/image?site=$Arg1" -Headers @{ Authorization = "Bearer $tok" } -Form $form | ConvertTo-Json -Depth 8
    }
    "smoke" {
        Write-Output "== 1/3 health check (public)"
        Invoke-RestMethod -Method Get -Uri "$Base/system/health" | ConvertTo-Json -Depth 5
        Write-Output "== 2/3 login"
        $t = Invoke-GtLogin
        $pre = $t.Substring(0, [Math]::Min(16, $t.Length))
        Write-Output ("token prefix: " + $pre + "... (saved to " + $TokenFile + ")")
        Write-Output "== 3/3 my account and managed sites"
        Invoke-GtRequest -Method Get -Uri "$Base/auth/me" | ConvertTo-Json -Depth 8
        Write-Output "== done: health plus site list means the integration works"
    }
    "doctor" {
        $ok = $true
        # 一次取到 token，后续各步复用（避免"文件读取"与"登录返回"两条路径不一致）
        $tok = Get-GtToken
        Write-Output "== 1/5 service health (public)"
        Invoke-RestMethod -Method Get -Uri "$Base/system/health" | ConvertTo-Json -Depth 5

        Write-Output "== 2/5 product and account permissions"
        Write-Output "   [product] /meta:"
        Invoke-RestMethod -Method Get -Uri "$Base/meta" | ConvertTo-Json -Depth 6
        $me = Invoke-RestMethod -Method Get -Uri "$Base/auth/me" -Headers @{ Authorization = "Bearer $tok" }
        $me | ConvertTo-Json -Depth 6
        if (-not $me.data.sites) { Write-Output "  ! no sites in response - the account may have no site grant"; $ok = $false }
        if ($me.data.tenant -and $me.data.tenant.api_enabled -eq $false) {
            Write-Output "  ! API is not enabled for this plan: open the site admin 'Plan and renewal' to start trial or upgrade; do not retry login"
            $ok = $false
        }
        if ($me.data.sites) {
            Write-Output "  -> site levels are in sites[].level (1=read / 2=write / 3=admin); run 'can <site> <action>' before writing"
        } else {
            Write-Output "  -> legacy server may not return site levels; check /sites and /system/openapi manually"
        }

        Write-Output "== 3/5 contract fingerprint (openapi is authoritative)"
        $oa = Invoke-WebRequest -Method Get -Uri "$Base/system/openapi" -UseBasicParsing
        Write-Output ("   http=" + [int]$oa.StatusCode + " bytes=" + $oa.RawContentLength)

        Write-Output "== 4/5 block contract (block-types)"
        # 该接口在 Windows PowerShell 5.1 下 Invoke-RestMethod 会返回 null/字符串（Content-Type 与解析差异），
        # 所以落盘到临时文件后按文本计数 —— 与 bash 版（curl + grep）行为一致。
        $text = ""
        if (Get-Command curl.exe -ErrorAction SilentlyContinue) {
            $tmp = [IO.Path]::GetTempFileName()
            try {
                & curl.exe -s -o $tmp -H "Authorization: Bearer $tok" "$Base/system/block-types" | Out-Null
                $text = [IO.File]::ReadAllText($tmp)
            } finally {
                Remove-Item $tmp -Force -ErrorAction SilentlyContinue
            }
        } else {
            Write-Output "   (skipped: curl.exe not available on this host)"
        }
        $count = ([regex]::Matches($text, '"block_type"')).Count
        Write-Output ("   block_types=" + $count)
        if ($text -and $count -le 0) {
            Write-Output ("   response: " + $text.Substring(0, [Math]::Min(120, $text.Length)))
            Write-Output "  ! block-types empty: check account permission or contract version"
            $ok = $false
        }

        Write-Output "== 5/5 site-level connectivity (optional)"
        if ($env:GT_DOCTOR_SITE) {
            Invoke-RestMethod -Method Get -Uri "$Base/sites/$($env:GT_DOCTOR_SITE)/health" -Headers @{ Authorization = "Bearer $tok" } | ConvertTo-Json -Depth 5
        } else {
            Write-Output "   (skipped; set GT_DOCTOR_SITE=<site> to probe one site)"
        }

        Write-Output ""
        if ($ok) { Write-Output "== doctor: OK (no blockers)" } else { Write-Output "== doctor: warnings above (see !; fix before continuing)" }
        Write-Output "== next: confirm the target site, run 'can <site> <action>' before writing, and tell the user the current state and next step"
    }
    "can" {
        if (-not $Arg1 -or -not $Arg2) { throw "Usage: gt-api.ps1 can <site> <action>" }
        $body = @{ site = $Arg1; action = $Arg2 } | ConvertTo-Json -Compress
        Invoke-GtRequest -Method Post -Uri "$Base/auth/can" -Json $body | ConvertTo-Json -Depth 8
    }
    "check" {
        if (-not $Arg1) { throw "Usage: gt-api.ps1 check <blueprint.json>" }
        if (-not (Test-Path $Arg1)) { throw "File not found: $Arg1" }
        $raw = Get-Content -LiteralPath $Arg1 -Raw -Encoding UTF8
        $dry = [regex]::Replace($raw, '"dry_run"\s*:\s*0', '"dry_run": 1')
        Invoke-GtRequest -Method Post -Uri "$Base/sites/apply" -Json $dry | ConvertTo-Json -Depth 10
    }
    default { throw "Usage: gt-api.ps1 onboard|smoke|doctor|can <site> <action>|check <blueprint.json>|login|get <path>|post <path> '<json>'|upload <site> <file>" }
}
