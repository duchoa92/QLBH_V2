<#
.SYNOPSIS
    Tạo hai gói phát hành trong dist:\
      - QLBH-Windows-Setup.zip
      - QLBH-Ubuntu-Server.tar.gz
#>
[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$dist = Join-Path $projectRoot 'dist'
$stagingRoot = Join-Path ([IO.Path]::GetTempPath()) ('qlbh-release-'+[Guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Force -Path $dist, $stagingRoot | Out-Null

try {
    # Setup.exe always comes from the same source snapshot as the archives.
    & (Join-Path $PSScriptRoot 'build-windows-setup.ps1')
    if ($LASTEXITCODE -ne 0) { throw "Không tạo được Setup.exe (mã $LASTEXITCODE)." }

    $winRoot = Join-Path $stagingRoot 'QLBH-Windows-Setup'
    New-Item -ItemType Directory -Force -Path $winRoot | Out-Null
    Copy-Item (Join-Path $dist 'QLBH-Setup.exe') (Join-Path $winRoot 'QLBH-Setup.exe') -Force
    Copy-Item (Join-Path $projectRoot 'docs\CAI-DAT-WINDOWS.md') (Join-Path $winRoot 'HUONG-DAN-WINDOWS.md') -Force
    $windowsZip = Join-Path $dist 'QLBH-Windows-Setup.zip'
    Remove-Item -LiteralPath $windowsZip -Force -ErrorAction SilentlyContinue
    Compress-Archive -Path $winRoot -DestinationPath $windowsZip -CompressionLevel Optimal

    $ubuntuRoot = Join-Path $stagingRoot 'QLBH-Ubuntu-Server'
    New-Item -ItemType Directory -Force -Path $ubuntuRoot | Out-Null
    $folders = 'app', 'bootstrap', 'config', 'database', 'deploy', 'lang', 'public', 'resources', 'routes', 'scripts', 'tests', 'camera-intelligence'
    foreach ($folder in $folders) {
        $source = Join-Path $projectRoot $folder
        if (Test-Path $source) { Copy-Item -LiteralPath $source -Destination (Join-Path $ubuntuRoot $folder) -Recurse -Force }
    }
    foreach ($file in 'artisan', 'composer.json', 'composer.lock', 'package.json', 'package-lock.json', 'postcss.config.js', 'tailwind.config.js', 'vite.config.js', 'phpunit.xml', '.env.example') {
        $source = Join-Path $projectRoot $file
        if (Test-Path $source) { Copy-Item -LiteralPath $source -Destination $ubuntuRoot -Force }
    }
    Copy-Item (Join-Path $projectRoot 'docs\CAI-DAT-UBUNTU.md') (Join-Path $ubuntuRoot 'HUONG-DAN-UBUNTU.md') -Force
    foreach ($unwanted in @(
        (Join-Path $ubuntuRoot '.env'),
        (Join-Path $ubuntuRoot 'public\hot'),
        (Join-Path $ubuntuRoot 'camera-intelligence\.venv'),
        (Join-Path $ubuntuRoot 'camera-intelligence\config.yaml'),
        (Join-Path $ubuntuRoot 'camera-intelligence\app\__pycache__')
    )) {
        if (Test-Path $unwanted) { Remove-Item -LiteralPath $unwanted -Recurse -Force }
    }
    $ubuntuPackage = Join-Path $dist 'QLBH-Ubuntu-Server.tar.gz'
    Remove-Item -LiteralPath $ubuntuPackage -Force -ErrorAction SilentlyContinue
    Push-Location $stagingRoot
    try { tar.exe -czf $ubuntuPackage 'QLBH-Ubuntu-Server' } finally { Pop-Location }

    Write-Host "Đã tạo: $windowsZip" -ForegroundColor Green
    Write-Host "Đã tạo: $ubuntuPackage" -ForegroundColor Green
} finally {
    if (Test-Path $stagingRoot) { Remove-Item -LiteralPath $stagingRoot -Recurse -Force }
}
