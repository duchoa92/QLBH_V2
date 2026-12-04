<#
.SYNOPSIS
    Tạo thư mục offline\ chứa mọi thành phần để cài QLBH trên máy KHÔNG có Internet.
    Chạy trên máy phát hành (có Internet, có PHP + Composer) trước khi build Setup.exe.
    scripts\build-release-packages.ps1 tự gọi script này.

    Kết quả (offline\):
      frankenphp-v<ver>.zip   FrankenPHP + PHP
      mysql-<ver>-winx64.zip  MySQL 8.4
      vc_redist.x64.exe       Visual C++ Runtime
      cacert.pem              Chứng chỉ gốc cho PHP (VietQR...)
      composer.phar           Composer (dự phòng)
      vendor.zip              Thư viện PHP đã cài sẵn (--no-dev)
      camera\                 (tùy chọn) Python, wheel thư viện AI, FFmpeg, MediaMTX
      MANIFEST.txt            Danh sách file, dung lượng, SHA256
    Ngoài ra tải model khuôn mặt vào camera-intelligence\models (nếu không dùng -SkipCamera).

    Chạy lại nhiều lần được: file đã có và đủ dung lượng sẽ được giữ (dùng -Force để tải lại).
#>
[CmdletBinding()]
param(
    [switch] $SkipCamera,
    [switch] $Force,
    [string] $FrankenPhpVersion = '1.13.6',
    [string] $MySqlVersion = '8.4.3',
    [string] $MediaMtxVersion = '1.16.1',
    [string] $PythonVersion = '3.12.10'
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$offline = Join-Path $projectRoot 'offline'
$cameraDir = Join-Path $offline 'camera'
New-Item -ItemType Directory -Force -Path $offline | Out-Null

function Step([string] $Text) { Write-Host "`n==> $Text" -ForegroundColor Cyan }

function Get-OfflineFile {
    param([Parameter(Mandatory)] [string[]] $Urls, [Parameter(Mandatory)] [string] $OutFile, [long] $MinBytes = 1)
    $name = Split-Path $OutFile -Leaf
    if (-not $Force -and (Test-Path -LiteralPath $OutFile) -and (Get-Item -LiteralPath $OutFile).Length -ge $MinBytes) {
        Write-Host "  Có sẵn: $name" -ForegroundColor DarkGray
        return
    }
    $part = "$OutFile.part"
    $last = $null
    foreach ($url in $Urls) {
        for ($i = 1; $i -le 3; $i++) {
            try {
                Write-Host "  Tải $name ($url)"
                Invoke-WebRequest -Uri $url -OutFile $part -UseBasicParsing
                if ((Get-Item -LiteralPath $part).Length -lt $MinBytes) { throw 'File tải về quá nhỏ (có thể là trang lỗi).' }
                Move-Item -LiteralPath $part -Destination $OutFile -Force
                return
            } catch { $last = $_; Start-Sleep -Seconds 2 }
        }
    }
    Remove-Item -LiteralPath $part -Force -ErrorAction SilentlyContinue
    throw "Không tải được $name`: $($last.Exception.Message)"
}

# ---------------- 1. Thành phần bắt buộc ----------------
Step "FrankenPHP $FrankenPhpVersion"
Get-OfflineFile -Urls "https://github.com/php/frankenphp/releases/download/v$FrankenPhpVersion/frankenphp-windows-x86_64.zip" `
    -OutFile (Join-Path $offline "frankenphp-v$FrankenPhpVersion.zip") -MinBytes 20MB

Step "MySQL $MySqlVersion (khoảng 250 MB)"
Get-OfflineFile -Urls "https://cdn.mysql.com/archives/mysql-8.4/mysql-$MySqlVersion-winx64.zip", "https://cdn.mysql.com/Downloads/MySQL-8.4/mysql-$MySqlVersion-winx64.zip" `
    -OutFile (Join-Path $offline "mysql-$MySqlVersion-winx64.zip") -MinBytes 100MB

Step 'Visual C++ Runtime, chứng chỉ gốc, Composer'
Get-OfflineFile -Urls 'https://aka.ms/vs/17/release/vc_redist.x64.exe' -OutFile (Join-Path $offline 'vc_redist.x64.exe') -MinBytes 5MB
Get-OfflineFile -Urls 'https://curl.se/ca/cacert.pem' -OutFile (Join-Path $offline 'cacert.pem') -MinBytes 100KB
Get-OfflineFile -Urls 'https://getcomposer.org/download/latest-stable/composer.phar' -OutFile (Join-Path $offline 'composer.phar') -MinBytes 1MB

# ---------------- 2. Thư viện PHP (vendor.zip) ----------------
Step 'Đóng gói thư viện PHP (vendor.zip, không gồm gói dev)'
$vendorZip = Join-Path $offline 'vendor.zip'
$lock = Join-Path $projectRoot 'composer.lock'
$needVendor = $Force -or -not (Test-Path -LiteralPath $vendorZip) -or ((Get-Item -LiteralPath $lock).LastWriteTimeUtc -gt (Get-Item -LiteralPath $vendorZip).LastWriteTimeUtc)
if (-not $needVendor) {
    Write-Host '  Có sẵn vendor.zip (composer.lock không đổi).' -ForegroundColor DarkGray
} else {
    # Chạy Composer bằng composer.phar + một PHP chạy được. Không dựa vào lệnh `composer`/`php` trong PATH:
    # lệnh composer.bat có thể có mà php không có -> lỗi "'php' is not recognized".
    # Nếu máy build không có PHP dùng được, lấy php.exe đi kèm FrankenPHP trong gói offline vừa tải.
    $composerPhar = Join-Path $offline 'composer.phar'
    if (-not (Test-Path -LiteralPath $composerPhar)) { throw 'Thiếu offline\composer.phar (bước tải Composer ở trên chưa thành công).' }
    $phpExe = $null
    $phpPrefix = @()
    $fpTemp = $null
    $phpCmd = Get-Command php -ErrorAction SilentlyContinue
    if ($phpCmd) {
        & $phpCmd.Source -r 'exit(extension_loaded("openssl") && extension_loaded("mbstring") ? 0 : 1);' 2>$null
        if ($LASTEXITCODE -eq 0) { $phpExe = $phpCmd.Source }
    }
    if (-not $phpExe) {
        Write-Host '  Máy build không có PHP trong PATH: dùng php.exe của FrankenPHP trong gói offline.' -ForegroundColor DarkGray
        $fpZip = Join-Path $offline "frankenphp-v$FrankenPhpVersion.zip"
        if (-not (Test-Path -LiteralPath $fpZip)) { throw "Thiếu $fpZip để lấy PHP chạy Composer." }
        $fpTemp = Join-Path ([IO.Path]::GetTempPath()) ('qlbh-php-' + [Guid]::NewGuid().ToString('N'))
        Expand-Archive -LiteralPath $fpZip -DestinationPath $fpTemp -Force
        $phpFile = Get-ChildItem -LiteralPath $fpTemp -Recurse -Filter 'php.exe' -File | Select-Object -First 1
        if ($phpFile) { $phpExe = $phpFile.FullName }
        else {
            $fpFile = Get-ChildItem -LiteralPath $fpTemp -Recurse -Filter 'frankenphp.exe' -File | Select-Object -First 1
            if (-not $fpFile) { throw 'Không thấy php.exe hoặc frankenphp.exe trong gói FrankenPHP.' }
            $phpExe = $fpFile.FullName
            $phpPrefix = @('php-cli')
        }
        # php.exe của FrankenPHP không tự nạp extension: tạo php.ini tạm (openssl, mbstring, curl... cho Composer).
        $phpDir = Split-Path $phpExe -Parent
        $extDir = Join-Path $phpDir 'ext'
        $caPath = (Join-Path $offline 'cacert.pem').Replace('\', '/')
        $ini = @('memory_limit=-1', 'allow_url_fopen=1', 'date.timezone=UTC', "openssl.cafile=`"$caPath`"", "curl.cainfo=`"$caPath`"")
        if (Test-Path -LiteralPath $extDir) {
            $ini += ('extension_dir="{0}"' -f $extDir.Replace('\', '/'))
            foreach ($e in 'openssl', 'mbstring', 'curl', 'zip', 'fileinfo') {
                if (Test-Path -LiteralPath (Join-Path $extDir "php_$e.dll")) { $ini += "extension=$e" }
            }
        }
        $phpIni = Join-Path $fpTemp 'php-build.ini'
        [IO.File]::WriteAllLines($phpIni, $ini, [Text.UTF8Encoding]::new($false))
        $phpPrefix = $phpPrefix + @('-c', $phpIni)
    }
    $stage = Join-Path ([IO.Path]::GetTempPath()) ('qlbh-vendor-' + [Guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Force -Path $stage | Out-Null
    try {
        Copy-Item -LiteralPath (Join-Path $projectRoot 'composer.json'), $lock -Destination $stage
        # Thư mục được khai báo trong autoload của composer.json: để bản đồ lớp (optimize) đầy đủ.
        foreach ($dir in 'app', 'database') {
            $src = Join-Path $projectRoot $dir
            if (Test-Path -LiteralPath $src) { Copy-Item -LiteralPath $src -Destination (Join-Path $stage $dir) -Recurse -Force }
        }
        Push-Location $stage
        try {
            $composerArgs = @('install', '--no-dev', '--optimize-autoloader', '--no-interaction', '--no-progress', '--no-scripts', '--ignore-platform-reqs')
            $env:COMPOSER_CAFILE = Join-Path $offline 'cacert.pem'
            $env:COMPOSER_HOME = Join-Path $stage '.composer-home'
            $prevEap = $ErrorActionPreference
            $ErrorActionPreference = 'Continue'   # Composer in tiến trình ra stderr; không coi đó là lỗi.
            try { & $phpExe @phpPrefix $composerPhar @composerArgs } finally { $ErrorActionPreference = $prevEap }
            if ($LASTEXITCODE -ne 0) { throw "composer install thất bại (mã $LASTEXITCODE)." }
            if (-not (Test-Path -LiteralPath (Join-Path $stage 'vendor\autoload.php'))) { throw 'Không thấy vendor\autoload.php sau composer install.' }
            Remove-Item -LiteralPath $vendorZip -Force -ErrorAction SilentlyContinue
            & tar.exe -a -cf $vendorZip vendor
            if ($LASTEXITCODE -ne 0) { throw "Không tạo được vendor.zip bằng tar.exe (mã $LASTEXITCODE)." }
        } finally { Pop-Location }
    } finally {
        Remove-Item -LiteralPath $stage -Recurse -Force -ErrorAction SilentlyContinue
        if ($fpTemp) { Remove-Item -LiteralPath $fpTemp -Recurse -Force -ErrorAction SilentlyContinue }
    }
    Write-Host ('  Đã tạo vendor.zip (' + [Math]::Round((Get-Item -LiteralPath $vendorZip).Length / 1MB, 1) + ' MB)') -ForegroundColor Green
}

# ---------------- 3. Camera AI (tùy chọn) ----------------
if ($SkipCamera) {
    Write-Host "`nBỏ qua Camera AI (-SkipCamera): máy khách muốn dùng Camera AI sẽ cần Internet." -ForegroundColor Yellow
} else {
    New-Item -ItemType Directory -Force -Path $cameraDir | Out-Null

    Step "Python $PythonVersion"
    Get-OfflineFile -Urls "https://www.python.org/ftp/python/$PythonVersion/python-$PythonVersion-amd64.exe" `
        -OutFile (Join-Path $cameraDir "python-$PythonVersion-amd64.exe") -MinBytes 20MB

    Step 'Thư viện Python cho Camera AI (wheel cho Windows x64, Python 3.12)'
    $wheelDir = Join-Path $cameraDir 'wheels'
    $haveWheels = (Test-Path -LiteralPath $wheelDir) -and (@(Get-ChildItem -LiteralPath $wheelDir -Filter '*.whl' -File).Count -gt 0)
    if ($haveWheels -and -not $Force) {
        Write-Host '  Có sẵn wheels.' -ForegroundColor DarkGray
    } else {
        $py = Get-Command py -ErrorAction SilentlyContinue
        $pyArgs = @()
        if ($py) { $pyExe = $py.Source; $pyArgs = @('-3') }
        else {
            $python = Get-Command python -ErrorAction SilentlyContinue
            if (-not $python) { throw 'Máy build cần Python 3 (có pip) để tải wheel cho Camera AI. Hoặc chạy lại với -SkipCamera.' }
            $pyExe = $python.Source
        }
        New-Item -ItemType Directory -Force -Path $wheelDir | Out-Null
        $req = Join-Path $projectRoot 'camera-intelligence\requirements.txt'
        & $pyExe @pyArgs -m pip download --dest $wheelDir --only-binary=:all: --platform win_amd64 --python-version 3.12 --implementation cp --abi cp312 -r $req
        if ($LASTEXITCODE -ne 0) { throw "pip download thất bại (mã $LASTEXITCODE). Kiểm tra requirements.txt có wheel cho Python 3.12 Windows." }
    }

    Step 'FFmpeg và MediaMTX'
    Get-OfflineFile -Urls 'https://github.com/BtbN/FFmpeg-Builds/releases/download/latest/ffmpeg-master-latest-win64-lgpl-shared.zip' `
        -OutFile (Join-Path $cameraDir 'ffmpeg-master-latest-win64-lgpl-shared.zip') -MinBytes 20MB
    Get-OfflineFile -Urls "https://github.com/bluenviron/mediamtx/releases/download/v$MediaMtxVersion/mediamtx_v${MediaMtxVersion}_windows_amd64.zip" `
        -OutFile (Join-Path $cameraDir "mediamtx_v${MediaMtxVersion}_windows_amd64.zip") -MinBytes 1MB

    Step 'Model nhận diện khuôn mặt (YuNet + SFace) vào camera-intelligence\models'
    $modelDir = Join-Path $projectRoot 'camera-intelligence\models'
    New-Item -ItemType Directory -Force -Path $modelDir | Out-Null
    $models = @(
        @{ Name = 'face_detection_yunet_2023mar.onnx'; Sha = '8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4'; Url = 'https://media.githubusercontent.com/media/opencv/opencv_zoo/main/models/face_detection_yunet/face_detection_yunet_2023mar.onnx' },
        @{ Name = 'face_recognition_sface_2021dec.onnx'; Sha = '0ba9fbfa01b5270c96627c4ef784da859931e02f04419c829e83484087c34e79'; Url = 'https://media.githubusercontent.com/media/opencv/opencv_zoo/main/models/face_recognition_sface/face_recognition_sface_2021dec.onnx' }
    )
    foreach ($m in $models) {
        $target = Join-Path $modelDir $m.Name
        if (Test-Path -LiteralPath $target) {
            if ((Get-FileHash -LiteralPath $target -Algorithm SHA256).Hash -ieq $m.Sha) { Write-Host "  Có sẵn: $($m.Name)" -ForegroundColor DarkGray; continue }
            Remove-Item -LiteralPath $target -Force
        }
        Get-OfflineFile -Urls $m.Url -OutFile $target -MinBytes 100KB
        $actual = (Get-FileHash -LiteralPath $target -Algorithm SHA256).Hash
        if ($actual -ine $m.Sha) { Remove-Item -LiteralPath $target -Force; throw "SHA-256 của $($m.Name) không khớp bản đã duyệt ($actual)." }
    }
}

# ---------------- 4. Bảng kê ----------------
Step 'Ghi MANIFEST.txt'
$lines = @("QLBH offline bundle - tạo lúc $(Get-Date -Format 'yyyy-MM-dd HH:mm')", '')
$total = 0
foreach ($f in Get-ChildItem -LiteralPath $offline -Recurse -File | Where-Object { $_.Name -ne 'MANIFEST.txt' -and $_.Extension -ne '.part' }) {
    $rel = $f.FullName.Substring($offline.Length + 1)
    $total += $f.Length
    $lines += ('{0,10:N1} MB  {1}' -f ($f.Length / 1MB), $rel)
}
$lines += ''
$lines += ('Tổng: {0:N0} MB' -f ($total / 1MB))
[IO.File]::WriteAllLines((Join-Path $offline 'MANIFEST.txt'), $lines, [Text.UTF8Encoding]::new($false))
Write-Host ('Hoàn tất. Gói offline: {0:N0} MB tại {1}' -f ($total / 1MB), $offline) -ForegroundColor Green
