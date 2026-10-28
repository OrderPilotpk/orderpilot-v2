<#
.SYNOPSIS
  Read-only check that the shared Meta app's WhatsApp callback is staging's again and staging answers.

.DESCRIPTION
  1. Meta's live callbacks equal the record saved before the first switch.
  2. Staging is up and enforces webhook signatures (an unsigned POST is rejected).
  3. Optional: the verify-token handshake against staging, with the token typed at a hidden prompt
     (press Enter to skip). The token is never written to disk, history or the console.
  Nothing is changed anywhere. Run it before a switch (baseline) and again after restoring.
#>
param(
    [string]$Record = (Join-Path $env:USERPROFILE '.orderpilot-local\meta-callback-record.json'),
    [string]$EnvFile = (Join-Path $PSScriptRoot '..\..\backend\.env'),
    [string]$StagingUrl = 'https://staging-api.orderpilot.pk',
    [switch]$SkipHandshake
)

$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Net.Http
$http = New-Object System.Net.Http.HttpClient
$http.Timeout = [TimeSpan]::FromSeconds(25)
$failed = 0

function Show([string]$name, [bool]$ok, [string]$detail) {
    if (-not $ok) { $script:failed++ }
    Write-Host ("{0,-6} {1,-46} {2}" -f $(if ($ok) { 'PASS' } else { 'FAIL' }), $name, $detail)
}
function Get-EnvValue([string]$key) {
    $line = Get-Content $EnvFile | Where-Object { $_ -match "^$key=" } | Select-Object -First 1
    if ($line) { ($line -replace "^$key=", '').Trim('"', "'") }
}
function Status([System.Net.Http.HttpRequestMessage]$request) {
    try { $r = $http.SendAsync($request).GetAwaiter().GetResult(); [pscustomobject]@{ Code = [int]$r.StatusCode; Body = $r.Content.ReadAsStringAsync().GetAwaiter().GetResult() } }
    catch { [pscustomobject]@{ Code = 0; Body = $_.Exception.Message } }
}

# 1. Meta's live callbacks against the record.
$saved = Get-Content $Record -Raw | ConvertFrom-Json
$appId = Get-EnvValue 'META_APP_ID'
$secret = Get-EnvValue 'META_APP_SECRET'
$live = Invoke-RestMethod -Uri "https://graph.facebook.com/v25.0/$appId/subscriptions?access_token=$appId|$secret" -TimeoutSec 25
$liveMap = @{}; foreach ($s in $live.data) { $liveMap[$s.object] = $s.callback_url }
$savedMap = @{}; foreach ($s in $saved.subscriptions) { $savedMap[$s.object] = $s.callback_url }
foreach ($object in $savedMap.Keys) {
    Show "Meta callback: $object" ($liveMap[$object] -eq $savedMap[$object]) $liveMap[$object]
}

# 2. Staging up, signature enforced.
$up = Status (New-Object System.Net.Http.HttpRequestMessage ([System.Net.Http.HttpMethod]::Get, "$StagingUrl/up"))
Show 'Staging health (/up)' ($up.Code -eq 200) "HTTP $($up.Code)"
$hook = "$StagingUrl/api/v1/whatsapp/meta-webhook"
$post = New-Object System.Net.Http.HttpRequestMessage ([System.Net.Http.HttpMethod]::Post, $hook)
$post.Content = New-Object System.Net.Http.StringContent ('{"object":"whatsapp_business_account","entry":[]}', [Text.Encoding]::UTF8, 'application/json')
$unsigned = Status $post
Show 'Staging rejects an unsigned POST' ($unsigned.Code -eq 403) "HTTP $($unsigned.Code)"

# 3. Optional handshake with staging's own verify token.
if (-not $SkipHandshake) {
    $secure = Read-Host 'Staging verify token (hidden; Enter to skip)' -AsSecureString
    if ($secure.Length -gt 0) {
        $plain = [Runtime.InteropServices.Marshal]::PtrToStringBSTR([Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure))
        $challenge = 'VERIFY_' + [guid]::NewGuid().ToString('N').Substring(0, 8)
        $url = "$hook`?hub.mode=subscribe&hub.verify_token=$([uri]::EscapeDataString($plain))&hub.challenge=$challenge"
        $plain = $null
        $handshake = Status (New-Object System.Net.Http.HttpRequestMessage ([System.Net.Http.HttpMethod]::Get, $url))
        Show 'Staging verify-token handshake' ($handshake.Code -eq 200 -and $handshake.Body -eq $challenge) "HTTP $($handshake.Code), challenge echoed: $($handshake.Body -eq $challenge)"
    } else { Write-Host 'SKIP   Staging verify-token handshake                  (no token entered)' }
}

Write-Host ''
if ($failed -eq 0) { Write-Host 'Staging looks restored.' } else { Write-Host "$failed check(s) failed."; exit 1 }
