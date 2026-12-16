function Resolve-KamalayaNode([string] $NodePath) {
    $candidates = @($NodePath, $env:KAMALAYA_NODE)
    $savedPath = Join-Path $PSScriptRoot 'frontend/.node-path.local'
    if (Test-Path -LiteralPath $savedPath) { $candidates += (Get-Content -Raw -LiteralPath $savedPath).Trim() }
    $installed = Get-Command node -All -ErrorAction SilentlyContinue
    if ($installed) { $candidates += $installed.Source }
    foreach ($candidate in $candidates) {
        if ($candidate -and (Test-Path -LiteralPath $candidate)) {
            $version = & $candidate -p 'process.versions.node'
            if ($LASTEXITCODE -eq 0 -and [version]$version -ge [version]'20.12.0') { return $candidate }
        }
    }
    throw 'Node.js >=20.12 diperlukan. Gunakan -NodePath dengan path node.exe yang sesuai.'
}
