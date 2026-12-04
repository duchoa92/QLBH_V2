<# Chạy QLBH bằng FrankenPHP ở terminal hiện tại, dùng cho phát triển. #>
[CmdletBinding()]
param([int] $Port = 8080)
$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$stateFile = 'C:\ProgramData\QLBH\frankenphp\runtime.json'
if (-not (Test-Path $stateFile)) { throw 'Chưa cấu hình FrankenPHP. Chạy scripts\install-windows-frankenphp.ps1 trước.' }
$state = Get-Content $stateFile -Raw | ConvertFrom-Json
if (-not (Test-Path $state.runtime)) { throw "Không tìm thấy runtime: $($state.runtime)" }
if ($state.port -ne $Port) {
    & (Join-Path $PSScriptRoot 'install-windows-frankenphp.ps1') -Port $Port -Development
    $state = Get-Content $stateFile -Raw | ConvertFrom-Json
}
& $state.runtime run --config $state.caddyfile
