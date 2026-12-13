$ErrorActionPreference = 'Stop'
Set-Location -LiteralPath $PSScriptRoot
$kamalayaPython = Join-Path $PSScriptRoot '.venv\Scripts\python.exe'
if (-not (Test-Path -LiteralPath $kamalayaPython)) {
    python -m venv .venv
    if ($LASTEXITCODE -ne 0) { throw 'Gagal membuat environment Python.' }
    & $kamalayaPython -m pip install -r requirements.txt
    if ($LASTEXITCODE -ne 0) { throw 'Gagal memasang dependency.' }
}
& $kamalayaPython app.py
