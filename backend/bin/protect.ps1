$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Security
$key = [Console]::In.ReadToEnd()
$bytes = [Text.Encoding]::UTF8.GetBytes($key)
$encrypted = [Security.Cryptography.ProtectedData]::Protect($bytes, $null, [Security.Cryptography.DataProtectionScope]::CurrentUser)
[Console]::Out.Write([Convert]::ToBase64String($encrypted))
