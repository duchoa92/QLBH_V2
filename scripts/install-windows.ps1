<#
.SYNOPSIS
    Cài QLBH trên Windows bằng FrankenPHP + MySQL.

    Mặc định chạy thật (PowerShell Run as administrator, cổng 80, tự chạy cùng Windows):
      powershell -ExecutionPolicy Bypass -File scripts\install-windows.ps1

    Chỉ để thử nghiệm:
      powershell -ExecutionPolicy Bypass -File scripts\install-windows.ps1 -Port 8080 -Development
#>
[CmdletBinding()]
param(
    [switch] $EnableFunnel,
    [switch] $SkipStaticIp,
    [switch] $SkipCamera,   # không cài nền tảng Camera AI (mặc định bộ cài truyền -SkipCamera, bỏ khi tích "Cài nền tảng camera cửa")
    [switch] $NoHttps,
    [switch] $InstallStartupTask,
    [switch] $Production,
    [switch] $Development,
    [int] $Port = 80
)

$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path

$installerArgs = @{ Port = $Port }
if ($InstallStartupTask) { $installerArgs.InstallStartupTask = $true }
if ($Production) { $installerArgs.Production = $true }
if ($Development) { $installerArgs.Development = $true }
if ($EnableFunnel) { $installerArgs.EnableFunnel = $true }
if ($NoHttps) { $installerArgs.NoHttps = $true }
& (Join-Path $PSScriptRoot 'install-windows-frankenphp.ps1') @installerArgs
if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }

# Camera AI (tùy chọn): cài ở chế độ chờ. Dùng gói offline\camera nếu có, không thì cần Internet.
if (-not $SkipCamera) {
    $cameraInstaller = Join-Path $projectRoot 'deploy\camera-platform\install-windows.ps1'
    if (Test-Path -LiteralPath $cameraInstaller) {
        & powershell.exe -NoProfile -ExecutionPolicy Bypass -File $cameraInstaller -Standby
        if ($LASTEXITCODE -ne 0) { Write-Warning 'Không cài được Camera AI. Web vẫn chạy; mở QLBH-Manager.bat > Cài Camera AI để thử lại.' }
    }
}
