param([switch]$IUnderstandDisposableDatabase)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest

if (-not $IUnderstandDisposableDatabase) {
    throw 'Explicit opt-in required: -IUnderstandDisposableDatabase'
}
if (-not [string]::IsNullOrWhiteSpace([Environment]::GetEnvironmentVariable('DB_URL', 'Process'))) {
    throw 'DB_URL is populated; refusing to provision or connect.'
}

$backendRoot = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$runId = [Guid]::NewGuid().ToString('N')
$nonce = ([Guid]::NewGuid().ToString('N') + [Guid]::NewGuid().ToString('N'))
$containerName = "orderpilot-d204c-pg-$runId"
$dbName = "orderpilot_d204c_${runId}_test"
$roleName = 'd204c_test_role'
$markerPath = Join-Path $backendRoot ".tmp-d204c-identity-$runId.json"
$configPath = Join-Path $backendRoot ".tmp-d204c-phpunit-$runId.xml"
$logPath = Join-Path ([IO.Path]::GetTempPath()) "orderpilot-d204c-$runId.log"
$containerId = $null
$pushed = $false
$failed = $false
$image = 'pgvector/pgvector:pg16'
$previousEnv = @{}
$envNames = @('APP_ENV','DB_CONNECTION','DB_HOST','DB_PORT','DB_DATABASE','DB_USERNAME','DB_PASSWORD','MAIL_MAILER','QUEUE_CONNECTION','D204C_DISPOSABLE_PG','D204C_IDENTITY_FILE','D204C_TEST_CONTAINER_ID','D204C_TEST_IMAGE_ID','D204C_TEST_SERVER_ADDRESS','D204C_TEST_HOST_PORT')
foreach ($name in $envNames) { $previousEnv[$name] = [Environment]::GetEnvironmentVariable($name, 'Process') }

function Invoke-D204CDocker { param([string[]]$Arguments)
    $output = & docker @Arguments 2>&1
    if ($LASTEXITCODE -ne 0) { throw "Docker command failed: $($Arguments[0]) $($Arguments[1]) - $output" }
    return ($output | Out-String).Trim()
}
function Get-D204CRunLabel { param([string]$Container)
    # Avoid nested quotes inside a Go template: Windows PowerShell's native
    # argument quoting can strip them before Docker's template parser sees them.
    $labelsJson = Invoke-D204CDocker -Arguments @('inspect','--format','{{json .Config.Labels}}',$Container)
    $labels = $labelsJson | ConvertFrom-Json
    return [string]$labels.'orderpilot.d204c.run'
}
function Invoke-D204CPhp { param([string[]]$Arguments)
    & php @Arguments 2>&1 | Tee-Object -FilePath $logPath -Append
    if ($LASTEXITCODE -ne 0) { throw "PHP validation failed: $($Arguments[0])" }
}

try {
    Push-Location $backendRoot
    $pushed = $true
    $null = Invoke-D204CDocker -Arguments @('version','--format','{{.Server.Version}}')
    $containerId = Invoke-D204CDocker -Arguments @('run','--detach','--name',$containerName,
        '--label',"orderpilot.d204c.run=$runId",'--publish','127.0.0.1::5432',
        '--env','POSTGRES_HOST_AUTH_METHOD=trust',$image)
    if ($containerId -notmatch '^[a-f0-9]{64}$') { throw 'New container did not return a full container ID.' }
    $verifiedId = Invoke-D204CDocker -Arguments @('inspect','--format','{{.Id}}',$containerName)
    $label = Get-D204CRunLabel -Container $containerName
    if ($verifiedId -ne $containerId -or $label -ne $runId) { throw 'New disposable container identity mismatch.' }
    $imageId = Invoke-D204CDocker -Arguments @('inspect','--format','{{.Image}}',$containerName)
    $serverAddress = Invoke-D204CDocker -Arguments @('inspect','--format','{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}',$containerName)
    $portMapping = Invoke-D204CDocker -Arguments @('port',$containerName,'5432/tcp')
    if ($imageId -notmatch '^sha256:[a-f0-9]{64}$' -or
        $serverAddress -notmatch '^\d{1,3}(\.\d{1,3}){3}$') { throw 'Disposable container network or image identity is ambiguous.' }
    if ($portMapping -notmatch '^127\.0\.0\.1:(\d{2,5})$') { throw 'Disposable PostgreSQL port is not bound only to loopback.' }
    $hostPort = $Matches[1]
    $ready = $false
    for ($attempt = 0; $attempt -lt 40; $attempt++) {
        & docker exec $containerName pg_isready -U postgres -d postgres *> $null
        if ($LASTEXITCODE -eq 0) { $ready = $true; break }
        Start-Sleep -Milliseconds 500
    }
    if (-not $ready) { throw 'Disposable PostgreSQL did not become ready.' }

    $null = Invoke-D204CDocker -Arguments @('exec',$containerName,'psql','-U','postgres','-d','postgres','-v','ON_ERROR_STOP=1','-c',"CREATE ROLE $roleName LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE")
    $null = Invoke-D204CDocker -Arguments @('exec',$containerName,'psql','-U','postgres','-d','postgres','-v','ON_ERROR_STOP=1','-c',"GRANT pg_monitor TO $roleName")
    $null = Invoke-D204CDocker -Arguments @('exec',$containerName,'psql','-U','postgres','-d','postgres','-v','ON_ERROR_STOP=1','-c',"CREATE DATABASE $dbName OWNER $roleName")
    $null = Invoke-D204CDocker -Arguments @('exec',$containerName,'psql','-U','postgres','-d',$dbName,'-v','ON_ERROR_STOP=1','-c','CREATE EXTENSION IF NOT EXISTS vector')
    $systemIdentifier = Invoke-D204CDocker -Arguments @('exec',$containerName,'psql','-U','postgres','-d',$dbName,'-At','-v','ON_ERROR_STOP=1','-c','SELECT system_identifier FROM pg_control_system()')
    if ($systemIdentifier -notmatch '^\d+$') { throw 'PostgreSQL system identity query returned an invalid value.' }
    $identitySql = "CREATE TABLE d204c_test_identity (run_id text, nonce text, system_identifier text, container_id text, image_id text, host_port text, server_address text); INSERT INTO d204c_test_identity VALUES ('$runId','$nonce','$systemIdentifier','$containerId','$imageId','$hostPort','$serverAddress'); GRANT SELECT ON d204c_test_identity TO $roleName;"
    $null = Invoke-D204CDocker -Arguments @('exec',$containerName,'psql','-U','postgres','-d',$dbName,'-v','ON_ERROR_STOP=1','-c',$identitySql)

    [ordered]@{ run_id=$runId; nonce=$nonce; container_id=$containerId; image_id=$imageId; server_address=$serverAddress; host_port=$hostPort; database=$dbName; role=$roleName; system_identifier=$systemIdentifier } |
        ConvertTo-Json -Compress | Set-Content -LiteralPath $markerPath -Encoding ascii
    $env:APP_ENV = 'testing'
    $env:DB_CONNECTION = 'pgsql'
    $env:DB_HOST = '127.0.0.1'
    $env:DB_PORT = $hostPort
    $env:DB_DATABASE = $dbName
    $env:DB_USERNAME = $roleName
    # .env files can repopulate an unset DB_PASSWORD on Windows. Use this
    # run-specific sentinel; the disposable PostgreSQL role uses local trust
    # auth and has no password, so this value is never an actual credential.
    $env:DB_PASSWORD = $nonce
    $env:MAIL_MAILER = 'array'
    $env:QUEUE_CONNECTION = 'sync'
    $env:D204C_DISPOSABLE_PG = '1'
    $env:D204C_IDENTITY_FILE = $markerPath
    $env:D204C_TEST_CONTAINER_ID = $containerId
    $env:D204C_TEST_IMAGE_ID = $imageId
    $env:D204C_TEST_SERVER_ADDRESS = $serverAddress
    $env:D204C_TEST_HOST_PORT = $hostPort

    if ((php -r "echo is_readable('vendor/autoload.php') ? 'yes' : 'no';") -ne 'yes') {
        throw 'PHP CLI cannot read the PHPUnit bootstrap in this terminal.'
    }
    Invoke-D204CPhp -Arguments @('tests/concurrency/D204CModelSwitchConcurrency.php','guard')
    Invoke-D204CPhp -Arguments @('tests/concurrency/D204CModelSwitchConcurrency.php','migrate')
    # PHPUnit RefreshDatabase recreates the disposable schema and removes the
    # run-specific identity table. Run guarded concurrency before PHPUnit.
    Invoke-D204CPhp -Arguments @('tests/concurrency/D204CModelSwitchConcurrency.php','run')
    Invoke-D204CPhp -Arguments @('tests/concurrency/D204CModelSwitchConcurrency.php','hold-run')

    # The tracked PHPUnit configuration forces SQLite. This disposable copy forces PostgreSQL.
    $xml = Get-Content -LiteralPath (Join-Path $backendRoot 'phpunit.xml') -Raw
    $xml = $xml.Replace('<env name="DB_CONNECTION" value="sqlite" force="true"/>','<env name="DB_CONNECTION" value="pgsql" force="true"/>')
    $xml = $xml.Replace('<env name="DB_DATABASE" value=":memory:" force="true"/>',"<env name=`"DB_DATABASE`" value=`"$dbName`" force=`"true`"/>")
    if ($xml -match 'value="sqlite"|value=":memory:"') { throw 'Temporary PHPUnit configuration still selects SQLite.' }
    Set-Content -LiteralPath $configPath -Value $xml -Encoding utf8
    $featureFiles = @('BillingModelSwitchTest.php','NoTrialMonthlySubscriptionTest.php','CommercialCutoffReconciliationTest.php','TrialExtensionAdminTest.php','SubscriptionPlanChangeTest.php','SubscriptionPaymentLifecycleTest.php','SubscriptionLifecycleTest.php','SubscriptionBillingApiFoundationTest.php','MonthlyBillingRecoveryAccessTest.php','MonthlyFeatureEntitlementTest.php','MonthlyPrepaidAccessEnforcementTest.php') |
        ForEach-Object { "tests/Feature/$_" }
    Invoke-D204CPhp -Arguments (@('vendor/bin/phpunit','--configuration',$configPath) + $featureFiles)
    Write-Output "D2.05 PASS - focused PostgreSQL tests, D2.04C regressions and operational-hold concurrency scenarios. Log: $logPath"
} catch {
    Write-Error "D2.04C FAIL - $($_.Exception.Message). Log: $logPath" -ErrorAction Continue
    $failed = $true
} finally {
    foreach ($name in $envNames) { [Environment]::SetEnvironmentVariable($name, $previousEnv[$name], 'Process') }
    if (Test-Path -LiteralPath $configPath) { Remove-Item -LiteralPath $configPath -Force }
    if (Test-Path -LiteralPath $markerPath) { Remove-Item -LiteralPath $markerPath -Force }
    try {
        $currentId = Invoke-D204CDocker -Arguments @('inspect','--format','{{.Id}}',$containerName)
        $currentLabel = Get-D204CRunLabel -Container $containerName
        if ($currentId -match '^[a-f0-9]{64}$' -and $currentLabel -eq $runId -and
            ($containerId -notmatch '^[a-f0-9]{64}$' -or $containerId -eq $currentId)) {
            $null = Invoke-D204CDocker -Arguments @('rm','--force',$currentId)
        } else { Write-Warning 'Container identity changed; cleanup refused.' }
    } catch {
        if ($containerId -match '^[a-f0-9]{64}$') {
            Write-Warning "Disposable container cleanup needs manual inspection: $($_.Exception.Message)"
        }
    }
    if ($pushed) { Pop-Location }
}
if ($failed) { exit 1 }
