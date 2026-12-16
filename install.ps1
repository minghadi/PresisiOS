param([string] $NodePath)
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'node-runtime.ps1')
$node = Resolve-KamalayaNode $NodePath
$env:PATH = (Split-Path $node) + [IO.Path]::PathSeparator + $env:PATH
Push-Location (Join-Path $PSScriptRoot 'backend')
try {
    composer install --no-interaction --prefer-dist
    if ($LASTEXITCODE -ne 0) { throw 'Composer install gagal.' }
    $databaseDriver = & php bin/database-info.php --driver
    if ($LASTEXITCODE -ne 0) { throw 'Konfigurasi database tidak valid.' }
    if ($databaseDriver -eq 'sqlite' -and (Test-Path '../data/kamalaya.sqlite3') -and -not (Test-Path 'var/kamalaya.sqlite3')) {
        php bin/import-legacy.php
        if ($LASTEXITCODE -ne 0) { throw 'Impor database gagal.' }
    }
} finally { Pop-Location }
Push-Location (Join-Path $PSScriptRoot 'frontend')
try {
    $npmCommand = Get-Command npm.cmd -ErrorAction Stop
    $npmCli = Join-Path (Split-Path $npmCommand.Source) 'node_modules/npm/bin/npm-cli.js'
    & $node $npmCli ci --no-audit --no-fund
    if ($LASTEXITCODE -ne 0) { throw 'npm ci gagal.' }
    & $node node_modules/next/dist/bin/next build
    if ($LASTEXITCODE -ne 0) { throw 'Build Next.js gagal.' }
    Set-Content -LiteralPath '.node-path.local' -Value $node
} finally { Pop-Location }
Push-Location (Join-Path $PSScriptRoot 'whatsapp')
try {
    $npmCommand = Get-Command npm.cmd -ErrorAction Stop
    $npmCli = Join-Path (Split-Path $npmCommand.Source) 'node_modules/npm/bin/npm-cli.js'
    & $node $npmCli ci --no-audit --no-fund
    if ($LASTEXITCODE -ne 0) { throw 'Instalasi WhatsApp worker gagal.' }
} finally { Pop-Location }
Write-Host 'Instalasi selesai. Jalankan start.ps1 untuk membuka Kamalaya.'
