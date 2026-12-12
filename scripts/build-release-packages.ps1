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
    [switch] $Force,         # tải lại toàn bộ gói offline
    [string] $GitHubRepo = '',
    [string] $Branch = 'main',
    [string] $Version = '',
    [switch] $NonInteractive
)

$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$dist = Join-Path $projectRoot 'dist'
$ubuntuOut = Join-Path $dist 'ubuntu'
$windowsOut = Join-Path $dist 'windows'
$stagingRoot = Join-Path ([IO.Path]::GetTempPath()) ('qlbh-release-'+[Guid]::NewGuid().ToString('N'))

$commit = ''
$version = 'dev-' + (Get-Date -Format 'yyyyMMddHHmmss')
$dirty = $true
try {
    $gitCommit = (& git -C $projectRoot rev-parse HEAD 2>$null | Out-String).Trim()
    if ($gitCommit -match '^[0-9a-f]{40,64}$') {
        $commit = $gitCommit
        $gitTag = (& git -C $projectRoot describe --tags --abbrev=0 2>$null | Out-String).Trim()
        if ($gitTag) { $version = $gitTag } else { $version = 'commit-' + $commit.Substring(0, 12) }
        $dirty = [bool] ((& git -C $projectRoot status --porcelain 2>$null | Out-String).Trim())
        if ($dirty) { $version += '-dirty-' + (Get-Date -Format 'yyyyMMddHHmm') }
    }
} catch { }
if (-not $GitHubRepo) { $GitHubRepo = (& git -C $projectRoot remote get-url origin 2>$null | Select-Object -First 1) }
if (-not $NonInteractive) {
    Write-Host "`nThông tin phát hành QLBH" -ForegroundColor Cyan
    $repoPrompt = Read-Host "URL kho GitHub (Enter để giữ '$GitHubRepo'; để trống nếu chưa cấu hình cập nhật)"
    if ($repoPrompt.Trim()) { $GitHubRepo = $repoPrompt.Trim() }
    if ($GitHubRepo -and $GitHubRepo -notmatch '^(git@github\.com:[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(?:\.git)?|https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(?:\.git)?)$') {
        throw 'URL kho không hợp lệ. Dùng git@github.com:OWNER/REPOSITORY.git hoặc https://github.com/OWNER/REPOSITORY.'
    }
    $branchPrompt = Read-Host "Nhánh phát hành (Enter để giữ '$Branch')"
    if ($branchPrompt.Trim()) { $Branch = $branchPrompt.Trim() }
    if ($Branch -notmatch '^[A-Za-z0-9][A-Za-z0-9._/-]*$' -or $Branch.Contains('..')) { throw 'Tên nhánh không hợp lệ.' }
    $versionPrompt = Read-Host "Phiên bản (Enter để tự lấy từ Git tag/commit: $version)"
    if ($versionPrompt.Trim()) { $Version = $versionPrompt.Trim() }
    if ($Version -and $Version -notmatch '^[A-Za-z0-9][A-Za-z0-9.+_-]{0,63}$') { throw 'Chuỗi phiên bản không hợp lệ.' }
}
if ($Version) { $version = $Version }
$confirm = $true
if (-not $NonInteractive) {
    $repoDisplay = if ($GitHubRepo) { $GitHubRepo } else { '(chưa cấu hình kiểm tra GitHub)' }
    Write-Host "`nRepository: $repoDisplay`nBranch: $Branch`nVersion: $version`nWorkspace dirty: $dirty" -ForegroundColor Yellow
    $confirm = (Read-Host 'Bắt đầu tạo bộ cài Windows và gói Ubuntu? [Y/n]').Trim().ToLowerInvariant() -notin @('n','no','k','không')
}
if (-not $confirm) { Write-Host 'Đã hủy trước khi tạo gói.'; return }
$releaseInfo = [ordered]@{ product = 'QLBH'; version = $version; commit = $commit; dirty = $dirty; repository = [string] $GitHubRepo; branch = $Branch; built_at = (Get-Date).ToUniversalTime().ToString('o') }
New-Item -ItemType Directory -Force -Path $dist, $ubuntuOut, $windowsOut, $stagingRoot | Out-Null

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
    & (Join-Path $PSScriptRoot 'build-windows-setup.ps1') -Version $version
    if ($LASTEXITCODE -ne 0) { throw "Không tạo được Setup.exe (mã $LASTEXITCODE)." }

    $winRoot = Join-Path $stagingRoot 'QLBH-Windows-Setup'
    New-Item -ItemType Directory -Force -Path $winRoot | Out-Null
    Copy-Item (Join-Path $dist 'QLBH-Setup.exe') (Join-Path $winRoot 'QLBH-Setup.exe') -Force
    Copy-Item (Join-Path $projectRoot 'docs\HUONG-DAN-WINDOWS.html') (Join-Path $winRoot 'HUONG-DAN-WINDOWS.html') -Force
    $managerSource = Join-Path $projectRoot 'tools\ubuntu-server-manager'
    if (Test-Path -LiteralPath $managerSource) {
        $managerOut = Join-Path $winRoot 'Ubuntu-Server-Manager'
        Copy-Item -LiteralPath $managerSource -Destination $managerOut -Recurse -Force
        $managerGuide = @(
            'QLBH Ubuntu Server Manager (chạy trên Windows để quản trị máy Ubuntu qua SSH).',
            'Yêu cầu Python 3 và kết nối Internet lần đầu để cài thư viện: mở terminal tại thư mục này, chạy: pip install paramiko',
            'Sau đó chạy Chay_Ubuntu_Manager.bat. Thiết lập GitHub repository và nhánh trong tab Triển khai & GitHub.'
        )
        [IO.File]::WriteAllLines((Join-Path $managerOut 'HUONG-DAN.txt'), $managerGuide, [Text.UTF8Encoding]::new($false))
    }
    $releaseJson = $releaseInfo | ConvertTo-Json -Depth 4
    [IO.File]::WriteAllText((Join-Path $winRoot 'release.json'), $releaseJson, [Text.UTF8Encoding]::new($false))
    $windowsRelease = Join-Path $windowsOut 'release'
    if (Test-Path -LiteralPath $windowsRelease) {
        $resolved = [IO.Path]::GetFullPath($windowsRelease)
        if (-not $resolved.StartsWith(([IO.Path]::GetFullPath($windowsOut) + [IO.Path]::DirectorySeparatorChar), [StringComparison]::OrdinalIgnoreCase)) { throw "Đường dẫn output Windows không an toàn: $resolved" }
        Remove-Item -LiteralPath $resolved -Recurse -Force
    }
    Copy-Item -LiteralPath $winRoot -Destination $windowsRelease -Recurse -Force
    $windowsZip = Join-Path $windowsOut 'QLBH-Windows-Setup.zip'
    Remove-Item -LiteralPath $windowsZip -Force -ErrorAction SilentlyContinue
    Compress-Archive -Path $windowsRelease -DestinationPath $windowsZip -CompressionLevel Optimal
    Copy-Item -LiteralPath $windowsZip -Destination (Join-Path $dist 'QLBH-Windows-Setup.zip') -Force

    # Ubuntu payload contains only runtime PHP files, built browser assets,
    # and Ubuntu tools. The Laravel PHP files remain necessary for the app to run.
    $ubuntuRoot = Join-Path $stagingRoot 'QLBH-Ubuntu-Server'
    New-Item -ItemType Directory -Force -Path $ubuntuRoot | Out-Null
    $folders = 'app', 'bootstrap', 'config', 'database', 'lang', 'public', 'routes'
    foreach ($folder in $folders) {
        $source = Join-Path $projectRoot $folder
        if (Test-Path $source) { Copy-Item -LiteralPath $source -Destination (Join-Path $ubuntuRoot $folder) -Recurse -Force }
    }
    foreach ($folder in @('resources\views', 'deploy\camera-platform', 'camera-intelligence')) {
        $source = Join-Path $projectRoot $folder
        if (Test-Path -LiteralPath $source) {
            $destination = Join-Path $ubuntuRoot $folder
            New-Item -ItemType Directory -Force -Path (Split-Path $destination -Parent) | Out-Null
            Copy-Item -LiteralPath $source -Destination $destination -Recurse -Force
        }
    }
    $ubuntuScripts = @('install-ubuntu.sh', 'install-ubuntu-scheduler.sh', 'install-network-helper.sh', 'install-camera-helper.sh', 'update.sh', 'check-update.sh', 'qlbh-doctor.sh', 'disk-health.sh', 'set-static-ip.sh', 'qlbh-backup-dir.sh', 'qlbh-screen-off.sh', 'qlbh-remote-access.sh', 'camera-platform-control.sh')
    New-Item -ItemType Directory -Force -Path (Join-Path $ubuntuRoot 'scripts') | Out-Null
    foreach ($name in $ubuntuScripts) {
        $source = Join-Path $projectRoot "scripts\$name"
        if (Test-Path -LiteralPath $source) { Copy-Item -LiteralPath $source -Destination (Join-Path $ubuntuRoot 'scripts') -Force }
    }
    foreach ($file in 'artisan', 'composer.json', 'composer.lock', '.env.example', 'README.md') {
        $source = Join-Path $projectRoot $file
        if (Test-Path $source) { Copy-Item -LiteralPath $source -Destination $ubuntuRoot -Force }
    }
    [IO.File]::WriteAllText((Join-Path $ubuntuRoot 'release.json'), $releaseJson, [Text.UTF8Encoding]::new($false))
    # Bộ Ubuntu cần thư viện PHP đã cài sẵn để chế độ file/offline không gọi Composer ra Internet.
    # build-offline-bundle.ps1 tạo vendor.zip; giải nén vào gói Ubuntu ở dạng vendor/.
    $vendorZip = Join-Path $projectRoot 'offline\vendor.zip'
    $composerPhar = Join-Path $projectRoot 'offline\composer.phar'
    if (Test-Path -LiteralPath $composerPhar) { Copy-Item -LiteralPath $composerPhar -Destination (Join-Path $ubuntuRoot 'composer.phar') -Force }
    if (Test-Path -LiteralPath $vendorZip) {
        Write-Host "`n==> Thêm vendor/ đã đóng gói vào bộ Ubuntu (hỗ trợ cài offline)" -ForegroundColor Cyan
        Expand-Archive -LiteralPath $vendorZip -DestinationPath $ubuntuRoot -Force
        if (-not (Test-Path -LiteralPath (Join-Path $ubuntuRoot 'vendor\autoload.php'))) { throw 'offline\vendor.zip không hợp lệ: thiếu vendor\autoload.php.' }
    } else {
        Write-Warning 'Không tìm thấy offline\vendor.zip; bộ Ubuntu này vẫn cài online được nhưng không thể cài offline.'
    }
    $ubuntuGuide = Join-Path $projectRoot 'docs\CAI-DAT-UBUNTU.md'
    if (Test-Path $ubuntuGuide) { Copy-Item $ubuntuGuide (Join-Path $ubuntuRoot 'HUONG-DAN-UBUNTU.md') -Force }
    foreach ($unwanted in @(
        (Join-Path $ubuntuRoot '.env'),
        (Join-Path $ubuntuRoot 'public\hot'),
        (Join-Path $ubuntuRoot 'public\certs'),
        (Join-Path $ubuntuRoot 'public\storage'),
        (Join-Path $ubuntuRoot 'camera-intelligence\.venv'),
        (Join-Path $ubuntuRoot 'camera-intelligence\config.yaml'),
        (Join-Path $ubuntuRoot 'camera-intelligence\app\__pycache__')
    )) {
        if (Test-Path $unwanted) { Remove-Item -LiteralPath $unwanted -Recurse -Force }
    }
    $ubuntuRelease = Join-Path $ubuntuOut 'release'
    if (Test-Path -LiteralPath $ubuntuRelease) {
        $resolved = [IO.Path]::GetFullPath($ubuntuRelease)
        if (-not $resolved.StartsWith(([IO.Path]::GetFullPath($ubuntuOut) + [IO.Path]::DirectorySeparatorChar), [StringComparison]::OrdinalIgnoreCase)) { throw "Đường dẫn output Ubuntu không an toàn: $resolved" }
        Remove-Item -LiteralPath $resolved -Recurse -Force
    }
    New-Item -ItemType Directory -Force -Path $ubuntuRelease | Out-Null
    Copy-Item -LiteralPath $ubuntuRoot -Destination $ubuntuRelease -Recurse -Force
    $ubuntuPackage = Join-Path $ubuntuOut 'QLBH-Ubuntu-Server.tar.gz'
    Remove-Item -LiteralPath $ubuntuPackage -Force -ErrorAction SilentlyContinue
    Push-Location $stagingRoot
    try {
        tar.exe -czf $ubuntuPackage 'QLBH-Ubuntu-Server'
        if ($LASTEXITCODE -ne 0) { throw "Tạo gói Ubuntu thất bại (mã $LASTEXITCODE)." }
    } finally { Pop-Location }
    Copy-Item -LiteralPath $ubuntuPackage -Destination (Join-Path $dist 'QLBH-Ubuntu-Server.tar.gz') -Force
    $hashLines = @("QLBH $version", "commit=$commit", "dirty=$dirty", "repository=$GitHubRepo", "branch=$Branch", "SHA256=$((Get-FileHash -LiteralPath $ubuntuPackage -Algorithm SHA256).Hash)")
    [IO.File]::WriteAllLines((Join-Path $ubuntuOut 'MANIFEST.txt'), $hashLines, [Text.UTF8Encoding]::new($false))
    Copy-Item -LiteralPath (Join-Path $ubuntuOut 'MANIFEST.txt') -Destination (Join-Path $windowsOut 'MANIFEST.txt') -Force

    Write-Host "Đã tạo: $windowsZip" -ForegroundColor Green
    Write-Host "Đã tạo: $ubuntuPackage" -ForegroundColor Green
    Write-Host "Thư mục Ubuntu: $ubuntuRelease" -ForegroundColor Green
    Write-Host "Thư mục Windows: $windowsRelease" -ForegroundColor Green
    Write-Host "Phiên bản: $version (dirty=$dirty; repo=$GitHubRepo)" -ForegroundColor Yellow
} finally {
    if (Test-Path $stagingRoot) { Remove-Item -LiteralPath $stagingRoot -Recurse -Force }
}
