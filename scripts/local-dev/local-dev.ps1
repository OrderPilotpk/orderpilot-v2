<#
.SYNOPSIS
  Start, stop or inspect the local WhatsApp -> Laravel -> Bedrock Sonnet test stack from THIS checkout.

.DESCRIPTION
  up      Preflight, then start the API (127.0.0.1:8000) and exactly one queue worker. -Tunnel also
          starts ngrok to the API port only, on the reserved domain from your ngrok config.
  down    Stop what 'up' started (process trees, so artisan serve's child goes too).
  status  Show what is running and the callback URL.

  Preflight refuses to start when: .env is missing or not APP_ENV=local, the database is not an
  isolated local-dev SQLite file, another queue worker is running anywhere (a second worker would
  share or steal jobs), port 8000 is taken, or Bedrock is not reachable as a non-root identity.
  Secrets are never printed.
#>
param(
    [ValidateSet('up', 'down', 'status')][string]$Action = 'status',
    [switch]$Tunnel,
    [string]$NgrokConfig = $env:NGROK_CONFIG
)

$ErrorActionPreference = 'Stop'
$repo = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$backend = Join-Path $repo 'backend'
$stateDir = Join-Path $backend 'storage\local-dev'
$pidFile = Join-Path $stateDir 'pids.json'
$envFile = Join-Path $backend '.env'

function Get-EnvValue([string]$key) {
    if (-not (Test-Path $envFile)) { return $null }
    $line = Get-Content $envFile | Where-Object { $_ -match "^$key=" } | Select-Object -First 1
    if ($line) { return ($line -replace "^$key=", '').Trim('"', "'") }
    return $null
}

function Get-QueueWorkers {
    Get-CimInstance Win32_Process -Filter "Name='php.exe'" | Where-Object { $_.CommandLine -match 'artisan(\.php)?"?\s+queue:(work|listen)' }
}

function Test-PortListening([int]$port) {
    [bool](Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue)
}

function Get-TunnelUrl {
    try { (Invoke-RestMethod -Uri 'http://127.0.0.1:4040/api/tunnels' -TimeoutSec 3).tunnels | Select-Object -First 1 -ExpandProperty public_url } catch { $null }
}

function Stop-Tree([int]$processId) {
    if (Get-Process -Id $processId -ErrorAction SilentlyContinue) { & taskkill /PID $processId /T /F | Out-Null }
}

switch ($Action) {
    'status' {
        Write-Host "Checkout: $repo"
        $pids = if (Test-Path $pidFile) { Get-Content $pidFile -Raw | ConvertFrom-Json } else { $null }
        foreach ($name in 'api', 'worker', 'ngrok') {
            $id = if ($pids) { $pids.$name } else { $null }
            $alive = $id -and (Get-Process -Id $id -ErrorAction SilentlyContinue)
            Write-Host ("{0,-7} {1}" -f $name, $(if ($alive) { "running (pid $id)" } else { 'stopped' }))
        }
        $workers = @(Get-QueueWorkers)
        Write-Host "queue workers on this machine: $($workers.Count)"
        $url = Get-TunnelUrl
        if ($url) { Write-Host "Meta callback URL: $url/api/v1/whatsapp/meta-webhook" }
    }

    'down' {
        if (Test-Path $pidFile) {
            $pids = Get-Content $pidFile -Raw | ConvertFrom-Json
            foreach ($name in 'ngrok', 'worker', 'api') { if ($pids.$name) { Stop-Tree $pids.$name } }
            Remove-Item $pidFile -Force
            Write-Host 'Stopped.'
        } else { Write-Host 'Nothing recorded as running.' }
    }

    'up' {
        if (Test-Path $pidFile) { throw "Already started (see 'status'). Run 'down' first." }
        if (-not (Test-Path $envFile)) { throw "backend\.env is missing. Copy backend\.env.local-dev.example and fill it in (docs\local-dev-whatsapp-sonnet.md)." }
        if ((Get-EnvValue 'APP_ENV') -ne 'local') { throw 'APP_ENV must be local.' }
        $db = (Get-EnvValue 'DB_DATABASE')
        if ((Get-EnvValue 'DB_CONNECTION') -ne 'sqlite' -or $db -notmatch 'local-dev') { throw 'DB_DATABASE must be an isolated SQLite file whose path contains "local-dev".' }
        if ((Get-EnvValue 'QUEUE_CONNECTION') -ne 'database') { throw 'QUEUE_CONNECTION must be database (a Redis queue could be shared with another worker).' }
        if (Test-PortListening 8000) { throw 'Port 8000 is already in use.' }
        if (@(Get-QueueWorkers).Count -gt 0) { throw 'Another queue worker is already running. Stop it first; two workers must never run against the same local stack.' }

        # Children use ONLY the dedicated profile: drop inherited static keys and any other exported profile.
        foreach ($k in 'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_SESSION_TOKEN') { Remove-Item "Env:$k" -ErrorAction SilentlyContinue }
        $env:AWS_PROFILE = Get-EnvValue 'AWS_PROFILE'
        if (-not $env:AWS_PROFILE) { throw 'AWS_PROFILE is not set in backend\.env.' }

        Push-Location $backend
        try {
            Write-Host "Preflight: Bedrock check as profile '$($env:AWS_PROFILE)'..."
            & php artisan local:bedrock-check
            if ($LASTEXITCODE -ne 0) { throw 'Bedrock check failed (if the session expired: aws login --profile ' + $env:AWS_PROFILE + ').' }
            & php artisan migrate --force --no-interaction | Out-Null
        } finally { Pop-Location }

        New-Item -ItemType Directory -Force $stateDir | Out-Null
        $api = Start-Process php -ArgumentList 'artisan', 'serve', '--host=127.0.0.1', '--port=8000' -WorkingDirectory $backend -PassThru -WindowStyle Hidden -RedirectStandardOutput (Join-Path $stateDir 'api.log') -RedirectStandardError (Join-Path $stateDir 'api.err.log')
        # Meta fetches menu flyers from the link the worker puts in the message, so the worker (only) gets the
        # public tunnel address as ASSET_URL. The API keeps local URLs, which the dashboard can load; ngrok's
        # browser warning page would break images in the browser.
        $publicAssetUrl = $null
        if ($Tunnel) {
            $cfg = if ($NgrokConfig) { $NgrokConfig } else { Join-Path (Split-Path $repo -Parent) 'WhatsappAgent
grok.yml' }
            if (Test-Path $cfg) {
                $d = ((Get-Content $cfg | Where-Object { $_ -match '^\s*domain:' } | Select-Object -First 1) -replace '^\s*domain:\s*', '').Trim()
                if ($d) { $publicAssetUrl = "https://$d" }
            }
        }
        if ($publicAssetUrl) { $env:ASSET_URL = $publicAssetUrl }
        $worker = Start-Process php -ArgumentList 'artisan', 'queue:work', '--sleep=1', '--tries=1', '--timeout=120' -WorkingDirectory $backend -PassThru -WindowStyle Hidden -RedirectStandardOutput (Join-Path $stateDir 'worker.log') -RedirectStandardError (Join-Path $stateDir 'worker.err.log')
        Remove-Item Env:ASSET_URL -ErrorAction SilentlyContinue
        $record = [ordered]@{ api = $api.Id; worker = $worker.Id; ngrok = $null }

        if ($Tunnel) {
            if (-not $NgrokConfig) { $NgrokConfig = Join-Path (Split-Path $repo -Parent) 'WhatsappAgent\ngrok.yml' }
            if (-not (Test-Path $NgrokConfig)) { Write-Warning "ngrok config not found. Pass -NgrokConfig <path> or set NGROK_CONFIG."; }
            else {
                $domain = (Get-Content $NgrokConfig | Where-Object { $_ -match '^\s*domain:' } | Select-Object -First 1) -replace '^\s*domain:\s*', ''
                $ng = Start-Process ngrok -ArgumentList 'http', '8000', "--url=$($domain.Trim())", '--config', $NgrokConfig -PassThru -WindowStyle Hidden -RedirectStandardOutput (Join-Path $stateDir 'ngrok.log')
                $record.ngrok = $ng.Id
            }
        }
        $record | ConvertTo-Json | Set-Content $pidFile
        Start-Sleep -Seconds 5
        Write-Host "API:    http://127.0.0.1:8000  (health: $(try { (Invoke-WebRequest http://127.0.0.1:8000/up -UseBasicParsing -TimeoutSec 5).StatusCode } catch { 'not up yet' }))"
        $url = if ($Tunnel) { Get-TunnelUrl } else { $null }
        if ($url) { Write-Host "Meta callback URL: $url/api/v1/whatsapp/meta-webhook" }
    }
}
