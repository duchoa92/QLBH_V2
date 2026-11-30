<#
.SYNOPSIS
    Chạy QLBH bằng FrankenPHP.

    Development (cổng riêng, không đụng dịch vụ khác):
      powershell -ExecutionPolicy Bypass -File scripts\install-windows-frankenphp.ps1 -Port 8080

    Production (cần Administrator, dùng cổng 80 và tự chạy lúc Windows khởi động):
      powershell -ExecutionPolicy Bypass -File scripts\install-windows-frankenphp.ps1 -Port 80 -InstallStartupTask -Production
#>
[CmdletBinding()]
param(
    [int] $Port = 8080,
    [switch] $InstallStartupTask,
    [switch] $Production,
    [switch] $EnableFunnel,
    [switch] $NoHttps,
    [string] $FrankenPhpVersion = '1.13.6',
    [string] $RuntimeRoot = 'C:\ProgramData\QLBH\frankenphp'
)

$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$configRoot = 'C:\ProgramData\QLBH\frankenphp'
$logsRoot = Join-Path $projectRoot 'storage\logs'
$taskName = 'QLBH FrankenPHP'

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
function Install-ManagedFrankenPhp {
    param([string] $Version)
    $archive = Join-Path $env:TEMP "frankenphp-v$Version.zip"
    $stage = Join-Path $env:TEMP "frankenphp-windows-$Version-stage"
    $url = "https://github.com/php/frankenphp/releases/download/v$Version/frankenphp-windows-x86_64.zip"

    Step "Tải FrankenPHP $Version (PHP 8.5)"
    if (-not (Test-Path $archive)) { Invoke-WebRequest -Uri $url -OutFile $archive -UseBasicParsing }
    if (Test-Path $stage) { Remove-Item -LiteralPath $stage -Recurse -Force }
    Expand-Archive -LiteralPath $archive -DestinationPath $stage -Force
    if (-not (Test-Path (Join-Path $stage 'frankenphp.exe'))) { throw "Gói FrankenPHP tải về không đúng định dạng: $url" }

    $managedBin = Join-Path $RuntimeRoot 'bin'
    if (Test-Path $managedBin) {
        $backup = "$managedBin-backup-$(Get-Date -Format 'yyyyMMddHHmmss')"
        Move-Item -LiteralPath $managedBin -Destination $backup
        Write-Host "Đã lưu runtime cũ tại $backup" -ForegroundColor Yellow
    }
    New-Item -ItemType Directory -Force -Path $RuntimeRoot | Out-Null
    Move-Item -LiteralPath $stage -Destination $managedBin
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
if (-not (Test-Path $phpIni)) {
    Copy-Item -LiteralPath (Join-Path $runtimeBin 'php.ini-production') -Destination $phpIni -Force
}
# The Windows archive includes the official PHP extension DLLs. Keep the
# production php.ini owned by QLBH and load only the extensions Laravel uses.
$extensionDir = (Join-Path $runtimeBin 'ext').Replace('\', '/')
$extensionConfig = @"

; QLBH FrankenPHP runtime extensions (begin)
extension_dir="$extensionDir"
extension=curl
extension=fileinfo
extension=gd
extension=intl
extension=mbstring
extension=openssl
extension=pdo_mysql
extension=pdo_sqlite
extension=zip
; Laravel 12.70 emits PHP 8.6 compatibility deprecations before the request
; handler is ready. Keep them out of the development error handler.
error_reporting=E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED
; QLBH FrankenPHP runtime extensions (end)
"@
$iniText = Get-Content $phpIni -Raw
$iniText = [regex]::Replace($iniText, '(?s)\r?\n; QLBH FrankenPHP runtime extensions.*\z', '')
[IO.File]::WriteAllText($phpIni, $iniText+$extensionConfig, [Text.UTF8Encoding]::new($false))
$requiredExtensions = 'curl', 'fileinfo', 'gd', 'intl', 'mbstring', 'openssl', 'pdo_mysql', 'pdo_sqlite', 'zip'
$modules = (& $phpCli -c $phpIni -m 2>&1 | Out-String)
if ($LASTEXITCODE -ne 0) { throw "PHP đi kèm FrankenPHP không chạy được: $modules" }
$loadedModules = @($modules -split "`r?`n" | ForEach-Object { $_.Trim() })
$missing = @($requiredExtensions | Where-Object { $_ -notin $loadedModules })
if ($missing.Count) { throw "FrankenPHP thiếu PHP extension: $($missing -join ', '). Không chuyển môi trường cho đến khi runtime có đủ extension này." }

Step 'Cài chứng chỉ gốc cho PHP'
. (Join-Path $PSScriptRoot 'qlbh-caddy-lib.ps1')
try { [void](Ensure-QlbhCaBundle -PhpIni $phpIni) } catch { Write-Host "Không tải được cacert.pem: $($_.Exception.Message)" -ForegroundColor Yellow }

Step 'Cài thư viện PHP (vendor)'
. (Join-Path $PSScriptRoot 'qlbh-caddy-lib.ps1')
if (-not (Test-Path (Join-Path $projectRoot 'vendor\autoload.php'))) {
    $composer = Install-QlbhComposerDeps -ProjectRoot $projectRoot -PhpCli $phpCli -PhpIni $phpIni
    if (-not $composer.Ok) { throw "composer install thất bại (mã $($composer.Code)):`r`n$($composer.Out)" }
    Write-Host 'Đã cài thư mục vendor.' -ForegroundColor Green
} else { Write-Host 'Đã có thư mục vendor.' }

Step 'Tạo cấu hình QLBH'
New-Item -ItemType Directory -Force -Path $configRoot, $logsRoot | Out-Null
. (Join-Path $PSScriptRoot 'qlbh-caddy-lib.ps1')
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
    $action = New-ScheduledTaskAction -Execute $frankenphp -Argument ('run --config "{0}"' -f (Join-Path $configRoot 'Caddyfile')) -WorkingDirectory $runtimeBin
    $trigger = New-ScheduledTaskTrigger -AtStartup
    $principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -RunLevel Highest
    $settings = New-ScheduledTaskSettingsSet -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 3 -RestartInterval ([TimeSpan]::FromMinutes(1))
    Register-ScheduledTask -TaskName $taskName -Action $action -Trigger $trigger -Principal $principal -Settings $settings -Force | Out-Null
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
