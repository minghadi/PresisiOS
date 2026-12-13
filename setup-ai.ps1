$ErrorActionPreference = 'Stop'
$secret = Read-Host 'OpenAI API key (input tersembunyi)' -AsSecureString
$ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secret)
try {
    $key = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr)
    [Environment]::SetEnvironmentVariable('OPENAI_API_KEY', $key, 'User')
} finally {
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr)
    $key = $null
}
Write-Host 'Tersimpan pada environment user Windows. Tutup server, buka terminal baru, lalu jalankan start.ps1. API berbayar terpisah dari langganan ChatGPT.'
