$ErrorActionPreference = 'Stop'
$taskRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$taskPreviousBundle = $env:LB_CA_BUNDLE
$script:taskCurlCa = ''
$script:taskOpenSslCa = ''
$script:taskServerArgs = @()
function php {
    if ($args.Count -ge 2 -and $args[0] -eq '-r') {
        if ($args[1] -match 'curl\.cainfo') { return $script:taskCurlCa }
        if ($args[1] -match 'openssl\.cafile') { return $script:taskOpenSslCa }
        throw 'Unexpected PHP configuration probe.'
    }
    $script:taskServerArgs = @($args)
}
Push-Location
try {
    $taskBundle = Join-Path $PSScriptRoot 'cloudinary-library-unit.php'
    $env:LB_CA_BUNDLE = $taskBundle
    . (Join-Path $taskRoot 'run-api.ps1')
    if ($script:taskServerArgs -notcontains "curl.cainfo=$taskBundle" -or
        $script:taskServerArgs -notcontains "openssl.cafile=$taskBundle" -or
        $script:taskServerArgs -notcontains '-S') { throw 'Explicit CA bundle was not passed to PHP.' }

    $env:LB_CA_BUNDLE = Join-Path $PSScriptRoot 'does-not-exist-ca.pem'
    $taskRejected = $false
    try { . (Join-Path $taskRoot 'run-api.ps1') } catch { $taskRejected = $true }
    if (-not $taskRejected) { throw 'A missing explicit CA bundle was not rejected.' }

    $env:LB_CA_BUNDLE = ''
    $script:taskCurlCa = $taskBundle
    $script:taskOpenSslCa = $taskBundle
    $script:taskServerArgs = @()
    . (Join-Path $taskRoot 'run-api.ps1')
    if ($script:taskServerArgs -contains '-d') { throw 'Existing PHP CA configuration was overridden.' }
    Write-Output 'CA launcher honors explicit configuration and rejects missing bundles.'
} finally {
    $env:LB_CA_BUNDLE = $taskPreviousBundle
    Pop-Location
}
