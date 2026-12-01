# Luce Bianca — Launch PHP Backend API Server
$apiDir = if ($PSScriptRoot) { "$PSScriptRoot\api" } else { "C:\Users\ULTRA PC\Desktop\lucebianca\api" }
Set-Location -Path $apiDir

# PHP's Windows cURL/OpenSSL builds need a CA bundle to verify HTTPS. Prefer
# the operator's explicit configuration; when PHP has none, use Git for
# Windows' installed trust bundle for local development. Never disable TLS
# certificate or hostname verification.
$phpArgs = @()
$curlCa = (& php -r "echo ini_get('curl.cainfo');" | Out-String).Trim()
$opensslCa = (& php -r "echo ini_get('openssl.cafile');" | Out-String).Trim()
$bundle = $env:LB_CA_BUNDLE
if ($bundle) {
    if (-not (Test-Path -LiteralPath $bundle -PathType Leaf)) {
        throw "LB_CA_BUNDLE does not point to a readable certificate bundle."
    }
    $phpArgs += '-d', "curl.cainfo=$bundle", '-d', "openssl.cafile=$bundle"
} elseif (-not $curlCa -or -not $opensslCa) {
    $existing = if ($curlCa) { $curlCa } else { $opensslCa }
    if ($existing -and (Test-Path -LiteralPath $existing -PathType Leaf)) {
        $bundle = $existing
    } elseif (-not $curlCa -and -not $opensslCa) {
        $gitCommand = Get-Command git.exe -ErrorAction SilentlyContinue
        if ($gitCommand) {
            $gitRoot = Split-Path -Parent (Split-Path -Parent $gitCommand.Source)
            foreach ($candidate in @(
                (Join-Path $gitRoot 'mingw64\etc\ssl\certs\ca-bundle.crt'),
                (Join-Path $gitRoot 'usr\ssl\certs\ca-bundle.crt')
            )) {
                if (Test-Path -LiteralPath $candidate -PathType Leaf) { $bundle = $candidate; break }
            }
        }
    }
    if ($bundle) {
        if (-not $curlCa) { $phpArgs += '-d', "curl.cainfo=$bundle" }
        if (-not $opensslCa) { $phpArgs += '-d', "openssl.cafile=$bundle" }
    } elseif (-not $curlCa -and -not $opensslCa) {
        Write-Warning 'No PHP CA bundle found. Set LB_CA_BUNDLE to a trusted PEM file to enable verified HTTPS.'
    }
}
Write-Host "Starting Luce Bianca API on http://localhost:8090 (IPv4 loopback)..." -ForegroundColor Green
php @phpArgs -S 127.0.0.1:8090 public/index.php
