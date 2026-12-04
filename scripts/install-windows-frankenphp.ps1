<#
.SYNOPSIS
    Chạy QLBH bằng FrankenPHP.

    Mặc định là chạy thật (production): cần Administrator, cổng 80, tự chạy lúc Windows khởi động,
    tự theo dõi và cập nhật khi đổi mạng:
      powershell -ExecutionPolicy Bypass -File scripts\install-windows-frankenphp.ps1

    Chỉ khi cần thử nghiệm (không tạo tác vụ nền, không đổi APP_ENV):
      powershell -ExecutionPolicy Bypass -File scripts\install-windows-frankenphp.ps1 -Port 8080 -Development
#>
[CmdletBinding()]
param(
    [int] $Port = 80,
    [switch] $InstallStartupTask,   # giữ để tương thích: mặc định luôn bật
    [switch] $Production,           # giữ để tương thích: mặc định luôn bật
    [switch] $Development,          # chỉ để thử nghiệm: tắt cả hai chế độ trên
    [switch] $EnableFunnel,
    [switch] $NoHttps,
    [string] $FrankenPhpVersion = '1.13.6',
    [string] $RuntimeRoot = 'C:\ProgramData\QLBH\frankenphp'
)

$ErrorActionPreference = 'Stop'
if ($Development) { $Production = $false; $InstallStartupTask = $false } else { $Production = $true; $InstallStartupTask = $true }
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$configRoot = 'C:\ProgramData\QLBH\frankenphp'
$logsRoot = Join-Path $projectRoot 'storage\logs'
$taskName = 'QLBH FrankenPHP'
. (Join-Path $PSScriptRoot 'qlbh-caddy-lib.ps1') # có hàm Find-QlbhOfflineFile (gói offline) và các hàm cài đặt dùng chung với QLBH Manager

function Step([string] $Text) { Write-Host "`n==> $Text" -ForegroundColor Cyan }
function Require-Admin {
    $principal = [Security.Principal.WindowsPrincipal] [Security.Principal.WindowsIdentity]::GetCurrent()
    if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
        throw 'Hãy mở PowerShell bằng Run as administrator rồi chạy lại.'
    }
}
function Find-FrankenPhp {
    $candidates = @(
        (Join-Path $RuntimeRoot 'bin\frankenphp.exe'),
        (Join-Path $RuntimeRoot '.frankenphp\frankenphp.exe'), # migration from the first preview installer
        (Join-Path $env:USERPROFILE '.frankenphp\frankenphp.exe'),
        (Get-Command frankenphp.exe -ErrorAction SilentlyContinue | Select-Object -ExpandProperty Source -ErrorAction SilentlyContinue)
    ) | Where-Object { $_ -and (Test-Path $_) }
    return $candidates | Select-Object -First 1
}
function Stop-QlbhRuntimeProcesses {
    # Dừng tác vụ nền + mọi frankenphp/php đang chạy từ thư mục runtime để Windows không khóa thư mục bin.
    Stop-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue
    $root = $RuntimeRoot.TrimEnd('\') + '\'
    Get-Process -ErrorAction SilentlyContinue | Where-Object {
        $_.Name -match '^(frankenphp|php|php-cgi|php-win|caddy)$' -and $_.Path -and $_.Path.StartsWith($root, [StringComparison]::OrdinalIgnoreCase)
    } | ForEach-Object { try { Stop-Process -Id $_.Id -Force -ErrorAction Stop } catch { } }
    Start-Sleep -Seconds 2
}
function Add-QlbhAvExclusion {
    # php.exe/frankenphp.exe không ký số nên hay bị Defender/AV xóa nhầm. Loại trừ thư mục runtime (cần Administrator).
    try { Add-MpPreference -ExclusionPath $RuntimeRoot -ErrorAction Stop; Write-Host "Đã thêm $RuntimeRoot vào danh sách loại trừ của Windows Defender." -ForegroundColor Green }
    catch { Write-Host "Không thêm được loại trừ Defender (có thể đang dùng phần mềm diệt virus khác). Hãy tự thêm thư mục $RuntimeRoot vào danh sách loại trừ." -ForegroundColor Yellow }
}
function Move-WithRetry {
    param([string] $From, [string] $To, [int] $Tries = 6)
    for ($i = 1; $i -le $Tries; $i++) {
        try { Move-Item -LiteralPath $From -Destination $To -ErrorAction Stop; return $true }
        catch { if ($i -eq $Tries) { return $false }; Start-Sleep -Seconds 2 }
    }
}
function Install-ManagedFrankenPhp {
    param([string] $Version)
    $archive = Join-Path $env:TEMP "frankenphp-v$Version.zip"
    $stage = Join-Path $env:TEMP "frankenphp-windows-$Version-stage"
    $url = "https://github.com/php/frankenphp/releases/download/v$Version/frankenphp-windows-x86_64.zip"

    Step "Chuẩn bị (dừng tiến trình cũ, loại trừ diệt virus)"
    New-Item -ItemType Directory -Force -Path $RuntimeRoot | Out-Null
    Add-QlbhAvExclusion
    Stop-QlbhRuntimeProcesses

    $offlineZip = Find-QlbhOfflineFile "frankenphp-v$Version*.zip" -MinBytes 20MB
    if (-not $offlineZip) { $offlineZip = Find-QlbhOfflineFile 'frankenphp-*.zip' -MinBytes 20MB }
    $fromOffline = [bool] $offlineZip
    if ($fromOffline) {
        Step "Dùng gói FrankenPHP có sẵn trong bộ cài (không cần Internet): $offlineZip"
        $archive = $offlineZip
    } else {
        Step "Tải FrankenPHP $Version (PHP 8.5) từ GitHub chính thức (php/frankenphp)"
        if (Test-Path $archive) { Remove-Item -LiteralPath $archive -Force -ErrorAction SilentlyContinue } # luôn tải mới, tránh dùng gói đã bị AV cắt/xóa file
        try { Invoke-WebRequest -Uri $url -OutFile $archive -UseBasicParsing }
        catch { throw "Không tải được FrankenPHP ($($_.Exception.Message)). Máy không có Internet thì chép thư mục 'offline' từ bộ cài đầy đủ vào $projectRoot rồi chạy lại." }
    }
    Write-Host ("SHA256 gói tải về: " + (Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash) -ForegroundColor DarkGray
    if (Test-Path $stage) { Remove-Item -LiteralPath $stage -Recurse -Force }
    Expand-Archive -LiteralPath $archive -DestinationPath $stage -Force
    Start-Sleep -Seconds 2 # cho AV quét xong
    foreach ($f in 'frankenphp.exe', 'php.exe') {
        if (-not (Test-Path (Join-Path $stage $f))) {
            if (-not $fromOffline) { Remove-Item -LiteralPath $archive -Force -ErrorAction SilentlyContinue }
            throw "Thiếu $f sau khi giải nén ($url). Nhiều khả năng phần mềm diệt virus đã xóa nó. Hãy thêm loại trừ cho '$env:TEMP' và '$RuntimeRoot' rồi chạy lại."
        }
    }

    $managedBin = Join-Path $RuntimeRoot 'bin'
    if (Test-Path $managedBin) {
        $backup = "$managedBin-backup-$(Get-Date -Format 'yyyyMMddHHmmss')"
        if (Move-WithRetry -From $managedBin -To $backup) {
            Write-Host "Đã lưu runtime cũ tại $backup" -ForegroundColor Yellow
        } else {
            # Thư mục vẫn bị khóa: xóa nội dung cũ nếu được, không thì cài sang thư mục bin mới.
            Remove-Item -LiteralPath $managedBin -Recurse -Force -ErrorAction SilentlyContinue
            if (Test-Path $managedBin) {
                $managedBin = Join-Path $RuntimeRoot "bin-$Version-$(Get-Date -Format 'yyyyMMddHHmmss')"
                Write-Host "Thư mục bin cũ vẫn đang bị khóa, cài runtime mới tại $managedBin" -ForegroundColor Yellow
            }
        }
    }
    if (-not (Move-WithRetry -From $stage -To $managedBin)) { throw "Không di chuyển được runtime mới vào $managedBin (đang bị khóa). Khởi động lại máy rồi chạy lại." }
    return (Join-Path $managedBin 'frankenphp.exe')
}

if ($Port -lt 1 -or $Port -gt 65535) { throw 'Port phải nằm trong khoảng 1-65535.' }
if ($InstallStartupTask -or $Production -or $EnableFunnel -or -not (Test-Path $RuntimeRoot)) { Require-Admin }

Step 'Tìm FrankenPHP'
$frankenphp = Find-FrankenPhp
if ($frankenphp) {
    $existingPhp = Join-Path (Split-Path $frankenphp -Parent) 'php.exe'
    $existingVersion = if (Test-Path $existingPhp) {
        $versionOutput = (& $existingPhp -v 2>$null | Select-Object -First 1 | Out-String)
        if ($versionOutput -match 'PHP\s+(\d+\.\d+)') { $matches[1] } else { '' }
    } else { '' }
}
if (-not $frankenphp -or $existingVersion -ne '8.5' -or -not $frankenphp.StartsWith($RuntimeRoot, [StringComparison]::OrdinalIgnoreCase)) {
    # Pin PHP 8.5: the current QLBH Laravel release is not compatible with the
    # PHP 8.6 deprecation emitted while loading its file session handler.
    $frankenphp = Install-ManagedFrankenPhp -Version $FrankenPhpVersion
}

Step 'Kiểm tra PHP runtime'
$runtimeBin = Split-Path $frankenphp -Parent
$phpCli = Join-Path $runtimeBin 'php.exe'
if (-not (Test-Path $phpCli)) { throw "Không tìm thấy php.exe đi kèm FrankenPHP tại $runtimeBin." }
$phpIni = Join-Path $runtimeBin 'php.ini'
# Visual C++ Runtime: php.exe và mysqld.exe cần. Dùng bản đóng gói sẵn nếu máy chưa có.
Step 'Kiểm tra Visual C++ Runtime'
if ((Test-Path "$env:WINDIR\System32\vcruntime140.dll") -and (Test-Path "$env:WINDIR\System32\msvcp140.dll")) {
    Write-Host 'Đã có Visual C++ Runtime.'
} else {
    $vcExe = Find-QlbhOfflineFile 'vc_redist.x64.exe' -MinBytes 5MB
    if ($vcExe) {
        $vcProc = Start-Process -FilePath $vcExe -ArgumentList '/install', '/quiet', '/norestart' -Wait -PassThru
        if ($vcProc.ExitCode -in 0, 1638, 3010) { Write-Host 'Đã cài Visual C++ Runtime từ gói offline.' -ForegroundColor Green }
        else { Write-Host "Cài Visual C++ Runtime thất bại (mã $($vcProc.ExitCode)). QLBH Manager sẽ thử lại." -ForegroundColor Yellow }
    } else {
        Write-Host 'Chưa có Visual C++ Runtime và không thấy gói offline; QLBH Manager sẽ tải khi có Internet.' -ForegroundColor Yellow
    }
}

# Dùng chung với nút "Kiểm tra & tự sửa lỗi" của QLBH Manager (qlbh-caddy-lib.ps1).
Set-QlbhPhpIniBlock -RuntimeBin $runtimeBin -PhpIni $phpIni
$missing = @(Get-QlbhMissingExtensions -PhpCli $phpCli -PhpIni $phpIni)
if ($missing.Count) { throw "FrankenPHP thiếu PHP extension: $($missing -join ', '). Không chuyển môi trường cho đến khi runtime có đủ extension này." }

Step 'Cài chứng chỉ gốc cho PHP'
try { [void](Ensure-QlbhCaBundle -PhpIni $phpIni) } catch { Write-Host "Không tải được cacert.pem: $($_.Exception.Message)" -ForegroundColor Yellow }

Step 'Cài thư viện PHP (vendor)'
if (-not (Test-Path (Join-Path $projectRoot 'vendor\autoload.php'))) {
    $composer = Install-QlbhComposerDeps -ProjectRoot $projectRoot -PhpCli $phpCli -PhpIni $phpIni
    if (-not $composer.Ok) { throw "composer install thất bại (mã $($composer.Code)):`r`n$($composer.Out)" }
    Write-Host 'Đã cài thư mục vendor.' -ForegroundColor Green
} else { Write-Host 'Đã có thư mục vendor.' }

Step 'Tạo cấu hình QLBH'
New-Item -ItemType Directory -Force -Path $configRoot, $logsRoot | Out-Null
$https = Write-QlbhCaddyfile -ProjectRoot $projectRoot -Port $Port -Https (-not $NoHttps) -ConfigRoot $configRoot
$state = [ordered]@{ app_root = $projectRoot; runtime = $frankenphp; php_cli = $phpCli; php_ini = $phpIni; port = $Port; https = $https.enabled; https_port = $https.port; https_ips = @($https.ips); caddyfile = (Join-Path $configRoot 'Caddyfile'); updated_at = (Get-Date).ToString('o') } | ConvertTo-Json
[IO.File]::WriteAllText((Join-Path $configRoot 'runtime.json'), $state, [Text.UTF8Encoding]::new($false))
$firewallPorts = @($Port); if ($https.enabled) { $firewallPorts += $https.port }
if (-not (Ensure-QlbhFirewall -Ports $firewallPorts)) { Write-Host "Chưa mở tường lửa (cần Administrator). Mở QLBH-Manager.bat > 'Mở cổng tường lửa'." -ForegroundColor Yellow }

if ($Production) {
    Step 'Bật cấu hình production'
    $envFile = Join-Path $projectRoot '.env'
    if (Test-Path $envFile) {
        $env = Get-Content $envFile -Raw
        $env = [regex]::Replace($env, '(?m)^APP_ENV=.*$', 'APP_ENV=production')
        $env = [regex]::Replace($env, '(?m)^APP_DEBUG=.*$', 'APP_DEBUG=false')
        [IO.File]::WriteAllText($envFile, $env, [Text.UTF8Encoding]::new($false))
    }
}

if ($EnableFunnel) {
    $envFile = Join-Path $projectRoot '.env'
    $debugEnabled = $true
    if (Test-Path $envFile) {
        $envText = Get-Content $envFile -Raw
        $debugMatch = [regex]::Match($envText, '(?mi)^APP_DEBUG\s*=\s*(.+?)\s*$')
        if ($debugMatch.Success) {
            $debugEnabled = $debugMatch.Groups[1].Value.Trim().Trim('"', "'") -match '^(1|true|yes|on)$'
        }
    }
    if ($debugEnabled) {
        throw 'Không bật Funnel khi APP_DEBUG=true. Chạy lại với -Production sau khi đã kiểm tra web trong LAN.'
    }
}

if ($InstallStartupTask) {
    Step 'Tạo tác vụ tự chạy FrankenPHP'
    Register-QlbhWebTask -ProjectRoot $projectRoot -TaskName $taskName
    Stop-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue
    Start-ScheduledTask -TaskName $taskName
} else {
    Write-Host "`nChưa tạo tác vụ nền. Chạy thử: & '$frankenphp' run --config '$configRoot\Caddyfile'" -ForegroundColor Yellow
}

if ($Production) {
    Step 'Cài trợ giúp hệ thống và lịch nền'
    & (Join-Path $PSScriptRoot 'install-windows-helper.ps1')
    if ($LASTEXITCODE -ne 0) { throw 'Không cài được trợ giúp đổi IP/nguồn Windows.' }
    & (Join-Path $PSScriptRoot 'install-windows-scheduler.ps1') -PhpPath $phpCli
    if ($LASTEXITCODE -ne 0) { throw 'Không cài được lịch chạy nền Laravel.' }
    & (Join-Path $PSScriptRoot 'install-windows-queue.ps1') -PhpPath $phpCli
    if ($LASTEXITCODE -ne 0) { Write-Warning 'Không cài được Queue Worker: web vẫn chạy, xuất file sẽ chạy trực tiếp (QUEUE_CONNECTION giữ nguyên).' }
}

if ($EnableFunnel) {
    Step 'Thiết lập Tailscale Funnel'
    $tailscale = @("$env:ProgramFiles\Tailscale\tailscale.exe", 'C:\Program Files (x86)\Tailscale\tailscale.exe') | Where-Object { Test-Path $_ } | Select-Object -First 1
    if (-not $tailscale) {
        if (-not (Get-Command winget -ErrorAction SilentlyContinue)) { throw 'Không có winget để cài Tailscale.' }
        winget install --id Tailscale.Tailscale -e --silent --accept-package-agreements --accept-source-agreements
        $tailscale = @("$env:ProgramFiles\Tailscale\tailscale.exe", 'C:\Program Files (x86)\Tailscale\tailscale.exe') | Where-Object { Test-Path $_ } | Select-Object -First 1
    }
    if (-not $tailscale) { throw 'Cài Tailscale xong nhưng không tìm thấy tailscale.exe.' }
    & $tailscale up --unattended
    if ($LASTEXITCODE -ne 0) {
        Write-Host 'Tailscale cần đăng nhập. Mở Tailscale, đăng nhập tài khoản tailnet rồi chạy lại lệnh với -EnableFunnel.' -ForegroundColor Yellow
    } else {
        & $tailscale funnel --bg $Port
        if ($LASTEXITCODE -ne 0) { throw 'Không bật được Funnel. Kiểm tra quyền Funnel, MagicDNS và HTTPS trong Tailscale Admin Console.' }
        $status = & $tailscale funnel status 2>&1 | Out-String
        $url = [regex]::Match($status, 'https://[a-zA-Z0-9.-]+\.ts\.net').Value
        if ($url) { Write-Host "Funnel đã sẵn sàng: $url" -ForegroundColor Green } else { Write-Host $status }
    }
}

Write-Host "`nHoàn tất. QLBH chạy tại http://127.0.0.1:$Port" -ForegroundColor Green
foreach ($ip in @($https.ips)) {
    Write-Host ("  Trong LAN: http://{0}:{1}" -f $ip, $Port)
    if ($https.enabled) { Write-Host ("  HTTPS (camera/điện thoại): https://{0}:{1}  - cài chứng chỉ bằng QLBH-Manager.bat" -f $ip, $https.port) }
}
