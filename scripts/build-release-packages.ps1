<#
.SYNOPSIS
    Tạo hai gói phát hành trong dist:\
      - QLBH-Windows-Setup.zip
      - QLBH-Ubuntu-Server.tar.gz
#>
[CmdletBinding()]
param(
    [switch] $SkipFrontend,  # bỏ qua npm ci + npm run build (đã build sẵn public\build)
    [switch] $SkipOffline,   # bỏ qua tạo gói offline (đã có thư mục offline\ đầy đủ)
    [switch] $SkipCamera,    # gói offline không kèm Camera AI (nhỏ hơn khoảng 400 MB)
    [switch] $Force          # tải lại toàn bộ gói offline
)

$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$dist = Join-Path $projectRoot 'dist'
$stagingRoot = Join-Path ([IO.Path]::GetTempPath()) ('qlbh-release-'+[Guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Force -Path $dist, $stagingRoot | Out-Null

try {
    # 1) Giao diện build sẵn: bộ cài không mang mã Vue gốc, máy khách không cần Node.js.
    if (-not $SkipFrontend) {
        Write-Host "`n==> Build giao diện (npm ci, npm run build)" -ForegroundColor Cyan
        Push-Location $projectRoot
        try {
            & npm.cmd ci
            if ($LASTEXITCODE -ne 0) { throw "npm ci thất bại (mã $LASTEXITCODE)." }
            & npm.cmd run build
            if ($LASTEXITCODE -ne 0) { throw "npm run build thất bại (mã $LASTEXITCODE)." }
            if (Test-Path (Join-Path $projectRoot 'scripts\copy-face-models.mjs')) {
                & node.exe (Join-Path $projectRoot 'scripts\copy-face-models.mjs')
                if ($LASTEXITCODE -ne 0) { throw "Không chép được model khuôn mặt cho trình duyệt (mã $LASTEXITCODE)." }
            }
        } finally { Pop-Location }
    }
    if (-not (Test-Path (Join-Path $projectRoot 'public\build\manifest.json'))) { throw 'Thiếu public\build\manifest.json: chạy npm run build trước.' }
    Remove-Item -LiteralPath (Join-Path $projectRoot 'public\hot') -Force -ErrorAction SilentlyContinue

    # 2) Gói offline (FrankenPHP, MySQL, vendor, Visual C++, Camera AI ...) đi kèm bộ cài.
    if (-not $SkipOffline) {
        $offlineArgs = @{}
        if ($SkipCamera) { $offlineArgs.SkipCamera = $true }
        if ($Force) { $offlineArgs.Force = $true }
        & (Join-Path $PSScriptRoot 'build-offline-bundle.ps1') @offlineArgs
    }

    # Setup.exe always comes from the same source snapshot as the archives.
    & (Join-Path $PSScriptRoot 'build-windows-setup.ps1')
    if ($LASTEXITCODE -ne 0) { throw "Không tạo được Setup.exe (mã $LASTEXITCODE)." }

    $winRoot = Join-Path $stagingRoot 'QLBH-Windows-Setup'
    New-Item -ItemType Directory -Force -Path $winRoot | Out-Null
    Copy-Item (Join-Path $dist 'QLBH-Setup.exe') (Join-Path $winRoot 'QLBH-Setup.exe') -Force
    Copy-Item (Join-Path $projectRoot 'docs\HUONG-DAN-WINDOWS.html') (Join-Path $winRoot 'HUONG-DAN-WINDOWS.html') -Force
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
