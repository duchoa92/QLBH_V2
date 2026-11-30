<#
.SYNOPSIS
    Cài QLBH trên Windows bằng FrankenPHP + MySQL.

    Development tại bộ gốc:
      powershell -ExecutionPolicy Bypass -File scripts\install-windows.ps1 -Port 8080

    Production (PowerShell Run as administrator):
      powershell -ExecutionPolicy Bypass -File scripts\install-windows.ps1 -Port 80 -InstallStartupTask -Production
#>
[CmdletBinding()]
param(
    [switch] $EnableFunnel,
    [switch] $SkipStaticIp,
    [switch] $NoHttps,
    [switch] $InstallStartupTask,
    [switch] $Production,
    [int] $Port = 8080
)

$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path

$installerArgs = @{ Port = $Port }
if ($InstallStartupTask) { $installerArgs.InstallStartupTask = $true }
if ($Production) { $installerArgs.Production = $true }
if ($EnableFunnel) { $installerArgs.EnableFunnel = $true }
if ($NoHttps) { $installerArgs.NoHttps = $true }
& (Join-Path $PSScriptRoot 'install-windows-frankenphp.ps1') @installerArgs
if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
