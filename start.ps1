param([string] $NodePath)
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'node-runtime.ps1')
$node = Resolve-KamalayaNode $NodePath
$backend = Join-Path $PSScriptRoot 'backend'
$frontend = Join-Path $PSScriptRoot 'frontend'
if (-not (Test-Path "$backend/vendor/autoload.php") -or -not (Test-Path "$frontend/.next/BUILD_ID")) {
    throw 'Jalankan install.ps1 dahulu untuk memasang dependency dan membangun frontend.'
}
foreach ($port in @(4180, 4182)) {
    if (Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue) { throw "Port $port sedang dipakai. Hentikan server Kamalaya sebelumnya." }
}
$databaseDriver = & php "$backend/bin/database-info.php" --driver
if ($LASTEXITCODE -ne 0) { throw 'Konfigurasi database tidak valid.' }
if ($databaseDriver -eq 'sqlite' -and (Test-Path "$PSScriptRoot/data/kamalaya.sqlite3") -and -not (Test-Path "$backend/var/kamalaya.sqlite3")) {
    & php "$backend/bin/import-legacy.php"
    if ($LASTEXITCODE -ne 0) { throw 'Impor database gagal.' }
}
& php "$backend/bin/database-info.php" --initialize
if ($LASTEXITCODE -ne 0) { throw 'Database belum dapat diakses. Periksa koneksi dan konfigurasi sebelum menjalankan aplikasi.' }
$env:FRONTEND_ORIGIN = 'http://127.0.0.1:4180'
$env:KAMALAYA_API_URL = 'http://127.0.0.1:4182'
New-Item -ItemType Directory -Path "$backend/var" -Force | Out-Null
$apiProcess = $null
$uiProcess = $null
$waProcess = $null
try {
    $apiProcess = Start-Process -FilePath (Get-Command php).Source -ArgumentList @('-S', '127.0.0.1:4182', '-t', 'public', 'public/index.php') -WorkingDirectory $backend -WindowStyle Hidden -PassThru -RedirectStandardOutput "$backend/var/server.log" -RedirectStandardError "$backend/var/server-error.log"
    $uiProcess = Start-Process -FilePath $node -ArgumentList @('node_modules/next/dist/bin/next', 'start', '--hostname', '127.0.0.1', '--port', '4180') -WorkingDirectory $frontend -WindowStyle Hidden -PassThru -RedirectStandardOutput "$backend/var/frontend.log" -RedirectStandardError "$backend/var/frontend-error.log"
    $waDirectory = Join-Path $PSScriptRoot 'whatsapp'
    if ($databaseDriver -eq 'mysql' -and (Test-Path "$waDirectory/node_modules/@whiskeysockets/baileys/package.json")) {
        $waProcess = Start-Process -FilePath $node -ArgumentList @('src/worker.mjs') -WorkingDirectory $waDirectory -WindowStyle Hidden -PassThru -RedirectStandardOutput "$backend/var/whatsapp.log" -RedirectStandardError "$backend/var/whatsapp-error.log"
    }
    Write-Host 'Kamalaya Symfony + React/Next.js berjalan di http://127.0.0.1:4180. Ctrl+C untuk berhenti.'
    while (-not $apiProcess.HasExited -and -not $uiProcess.HasExited) { Start-Sleep -Seconds 1 }
    throw 'Salah satu layanan berhenti. Periksa log pada backend/var.'
} finally {
    foreach ($child in @($apiProcess, $uiProcess,$waProcess)) { if ($child -and -not $child.HasExited) { Stop-Process -Id $child.Id -ErrorAction SilentlyContinue } }
}
