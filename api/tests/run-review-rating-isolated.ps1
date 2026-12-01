$ErrorActionPreference = 'Stop'
$projectRoot = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../..'))
$temporaryRoot = [IO.Path]::GetFullPath((Join-Path $projectRoot 'tmp'))
New-Item -ItemType Directory -Path $temporaryRoot -Force | Out-Null
$runName = 'lb-review-rating-' + [Guid]::NewGuid().ToString('N')
$scratchRoot = [IO.Path]::GetFullPath((Join-Path $temporaryRoot $runName))
if (-not $scratchRoot.StartsWith($temporaryRoot + [IO.Path]::DirectorySeparatorChar, [StringComparison]::OrdinalIgnoreCase)) { throw 'Invalid fixture path.' }
$dataPath = Join-Path $scratchRoot ('lb-migration-verify-' + [Guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $dataPath -Force | Out-Null
$mysqlServer = (Get-Command mysqld -ErrorAction Stop).Source
$mysqlClient = (Get-Command mysql -ErrorAction Stop).Source
$mysqlAdmin = (Get-Command mysqladmin -ErrorAction Stop).Source
$php = (Get-Command php -ErrorAction Stop).Source
$basedir = Split-Path (Split-Path $mysqlServer -Parent) -Parent
function Get-FreePort {
    $listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, 0)
    $listener.Start()
    try { return $listener.LocalEndpoint.Port } finally { $listener.Stop() }
}
$mysqlPort = Get-FreePort
$apiPort = Get-FreePort
while ($apiPort -eq $mysqlPort) { $apiPort = Get-FreePort }
$mysqlProcess = $null
$apiProcess = $null
$verifiedInstance = $false
$fixturePassword = 'synthetic-review-only-12345'
$passwordSet = $false
try {
    & $mysqlServer --no-defaults --initialize-insecure "--basedir=$basedir" "--datadir=$dataPath" 2>&1 | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'Scratch MySQL initialization failed.' }
    $arguments = @('--no-defaults', "--basedir=`"$basedir`"", "--datadir=`"$dataPath`"", "--port=$mysqlPort", '--bind-address=127.0.0.1', '--mysqlx=0', '--skip-log-bin', '--console')
    $mysqlProcess = Start-Process -FilePath $mysqlServer -ArgumentList $arguments -WindowStyle Hidden -PassThru -RedirectStandardOutput (Join-Path $scratchRoot 'mysql.out') -RedirectStandardError (Join-Path $scratchRoot 'mysql.err')
    $mysqlArgs = @('--no-defaults', '--protocol=tcp', '--host=127.0.0.1', "--port=$mysqlPort", '--user=root', '--batch', '--skip-column-names', '--connect-timeout=1')
    $actualPath = $null
    for ($attempt = 0; $attempt -lt 60; $attempt++) {
        $ErrorActionPreference = 'Continue'
        try { $actualPath = & $mysqlClient @mysqlArgs --execute='SELECT @@datadir' 2>$null }
        finally { $ErrorActionPreference = 'Stop' }
        if ($LASTEXITCODE -eq 0 -and $actualPath) { break }
        Start-Sleep -Milliseconds 500
    }
    if (-not $actualPath) { throw 'Scratch MySQL did not become ready.' }
    $reported = [IO.Path]::GetFullPath(([string]$actualPath).Trim()).TrimEnd('\', '/')
    $expected = [IO.Path]::GetFullPath($dataPath).TrimEnd('\', '/')
    if (-not $reported.Equals($expected, [StringComparison]::OrdinalIgnoreCase)) { throw 'Scratch MySQL identity mismatch.' }
    $verifiedInstance = $true
    Get-Content -LiteralPath (Join-Path $projectRoot 'database/schema.sql') -Raw | & $mysqlClient @mysqlArgs
    if ($LASTEXITCODE -ne 0) { throw 'Scratch schema import failed.' }
    & $mysqlClient @mysqlArgs "--execute=ALTER USER 'root'@'localhost' IDENTIFIED BY '$fixturePassword'"
    if ($LASTEXITCODE -ne 0) { throw 'Scratch database password setup failed.' }
    $passwordSet = $true
    $env:DB_HOST = '127.0.0.1'; $env:DB_PORT = [string]$mysqlPort; $env:DB_NAME = 'lucebianca'; $env:DB_USER = 'root'; $env:DB_PASS = $fixturePassword
    $env:LB_REVIEW_SCRATCH_DIR = $dataPath
    $env:JWT_SECRET = 'synthetic-review-mysql-fixture-secret-1234567890'
    $env:APP_ENV = 'testing'; $env:APP_DEBUG = 'false'; $env:RESEND_API_KEY = ''; $env:GOOGLE_CLIENT_ID = ''
    $env:CLOUDINARY_CLOUD_NAME = ''; $env:CLOUDINARY_API_KEY = ''; $env:CLOUDINARY_API_SECRET = ''
    $env:RATE_LIMIT_STORAGE_DIR = Join-Path $scratchRoot 'rate-limits'
    & $php (Join-Path $PSScriptRoot 'review-rating-mysql-fixture.php') seed
    if ($LASTEXITCODE -ne 0) { throw 'Scratch fixture setup failed.' }
    $env:LB_REVIEW_HTTP_ORIGIN = "http://127.0.0.1:$apiPort"
    $apiProcess = Start-Process -FilePath $php -ArgumentList @('-S', "127.0.0.1:$apiPort", 'public/index.php') -WorkingDirectory (Join-Path $projectRoot 'api') -WindowStyle Hidden -PassThru -RedirectStandardOutput (Join-Path $scratchRoot 'api.out') -RedirectStandardError (Join-Path $scratchRoot 'api.err')
    $ready = $false
    for ($attempt = 0; $attempt -lt 40; $attempt++) {
        if ($apiProcess.HasExited) { throw 'Scratch API exited before becoming ready.' }
        try { Invoke-WebRequest -UseBasicParsing -Uri "$env:LB_REVIEW_HTTP_ORIGIN/api/health" -TimeoutSec 1 | Out-Null; $ready = $true; break } catch { Start-Sleep -Milliseconds 250 }
    }
    if (-not $ready) { throw 'Scratch API did not become ready.' }
    & node (Join-Path $PSScriptRoot 'review-rating-mysql-http.mjs')
    if ($LASTEXITCODE -ne 0) { throw 'Scratch HTTP test failed.' }
    & $php (Join-Path $PSScriptRoot 'review-rating-mysql-fixture.php') verify
    if ($LASTEXITCODE -ne 0) { throw 'Scratch database verification failed.' }
    & $php (Join-Path $PSScriptRoot 'review-rating-mysql-fixture.php') seed-pagination
    if ($LASTEXITCODE -ne 0) { throw 'Scratch pagination fixture setup failed.' }
    $env:LB_REVIEW_PHP = $php
    & node (Join-Path $PSScriptRoot 'review-pagination-mysql-http.mjs')
    if ($LASTEXITCODE -ne 0) { throw 'Scratch review pagination test failed.' }
    & node (Join-Path $PSScriptRoot 'review-quota-mysql-concurrency.mjs')
    if ($LASTEXITCODE -ne 0) { throw 'Scratch concurrent review quota test failed.' }
    & $php (Join-Path $PSScriptRoot 'review-quota-isolated.php')
    if ($LASTEXITCODE -ne 0) { throw 'Scratch review quota policy test failed.' }
} finally {
    if ($apiProcess -and -not $apiProcess.HasExited) { Stop-Process -Id $apiProcess.Id -Force; $apiProcess.WaitForExit() }
    if ($verifiedInstance) {
        $adminArgs = @('--no-defaults', '--protocol=tcp', '--host=127.0.0.1', "--port=$mysqlPort", '--user=root')
        if ($passwordSet) { $adminArgs += "--password=$fixturePassword" }
        $ErrorActionPreference = 'Continue'
        try { & $mysqlAdmin @adminArgs shutdown 2>$null } finally { $ErrorActionPreference = 'Stop' }
    }
    # Windows mysqld may spawn the actual server as a child; identify only the
    # PID written by this fixture's uniquely named log, never another service.
    $fixtureLog = Join-Path $scratchRoot 'mysql.err'
    if (Test-Path -LiteralPath $fixtureLog) {
        $content = Get-Content -LiteralPath $fixtureLog -Raw
        if ($content -match 'starting as process (\d+)') {
            $fixturePid = [int]$Matches[1]
            $fixtureProcess = Get-Process -Id $fixturePid -ErrorAction SilentlyContinue
            if ($fixtureProcess -and $fixtureProcess.Path -eq $mysqlServer) {
                if (-not $fixtureProcess.WaitForExit(5000)) { Stop-Process -Id $fixturePid -Force; $fixtureProcess.WaitForExit() }
            }
        }
    }
    if (Test-Path -LiteralPath $scratchRoot) {
        $resolved = (Resolve-Path -LiteralPath $scratchRoot).Path
        if (-not $resolved.Equals($scratchRoot, [StringComparison]::OrdinalIgnoreCase) -or -not (Split-Path $resolved -Leaf).StartsWith('lb-review-rating-')) { throw 'Refusing unsafe cleanup.' }
        Remove-Item -LiteralPath $resolved -Recurse -Force
    }
}
