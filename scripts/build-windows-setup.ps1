<# Build a single-file QLBH Setup.exe using Inno Setup 6. Run from any directory. #>
[CmdletBinding()]
param(
    [string] $CompilerPath = '',
    [string] $Version = '1.0.0',
    [string] $OutputDir = ''
)
$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
if (-not $CompilerPath) {
    $candidates = @(
        (Join-Path $env:ProgramFiles 'Inno Setup 6\ISCC.exe'),
        (Join-Path ${env:ProgramFiles(x86)} 'Inno Setup 6\ISCC.exe'),
        (Join-Path $env:LOCALAPPDATA 'Programs\Inno Setup 6\ISCC.exe')
    )
    $CompilerPath = $candidates | Where-Object { Test-Path $_ } | Select-Object -First 1
}
if (-not $CompilerPath -or -not (Test-Path $CompilerPath)) {
    throw 'Chưa tìm thấy ISCC.exe. Cài Inno Setup 6 rồi chạy lại scripts\build-windows-setup.ps1.'
}
$scriptPath = Join-Path $projectRoot 'deploy\windows-installer\QLBH.iss'
if (-not $OutputDir) { $OutputDir = Join-Path $projectRoot 'dist\windows\release' }
New-Item -ItemType Directory -Force -Path $OutputDir | Out-Null
& $CompilerPath /Qp "/DProductVersion=$Version" "/O$OutputDir" $scriptPath
if ($LASTEXITCODE -ne 0) { throw "Inno Setup build thất bại (mã $LASTEXITCODE)." }
Write-Host "Đã tạo bộ cài: $(Join-Path $OutputDir 'QLBH-Setup.exe')" -ForegroundColor Green
