<#
.SYNOPSIS
    Chuyển MySQL đang chạy từ Laragon sang Windows Service độc lập, giữ database qlbh và cổng 3307.

    Chạy PowerShell bằng Run as administrator:
      powershell -ExecutionPolicy Bypass -File scripts\migrate-mysql-windows-service.ps1
#>
[CmdletBinding()]
param(
    [string] $ServiceName = 'QLBHMySQL',
    [int] $Port = 3307,
    [string] $SourceRoot = 'C:\laragon\bin\mysql\mysql-8.4.3-winx64',
    [string] $RuntimeRoot = 'C:\ProgramData\QLBH\mysql'
)

$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$sourceBin = Join-Path $SourceRoot 'bin'
$sourceMysql = Join-Path $sourceBin 'mysql.exe'
$sourceDump = Join-Path $sourceBin 'mysqldump.exe'
$sourceAdmin = Join-Path $sourceBin 'mysqladmin.exe'
$sourceServer = Join-Path $sourceBin 'mysqld.exe'
$sourceConfig = Join-Path $SourceRoot 'my.ini'
$backupRoot = 'C:\ProgramData\QLBH\backup'
$runtimeBin = Join-Path $RuntimeRoot 'bin'
$runtimeServer = Join-Path $runtimeBin 'mysqld.exe'
$runtimeMysql = Join-Path $runtimeBin 'mysql.exe'
$dataRoot = Join-Path $RuntimeRoot 'data'
$configPath = Join-Path $RuntimeRoot 'my.ini'

function Step([string] $text) { Write-Host "`n==> $text" -ForegroundColor Cyan }
function Require-Admin {
    $principal = [Security.Principal.WindowsPrincipal] [Security.Principal.WindowsIdentity]::GetCurrent()
    if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Hãy mở PowerShell bằng Run as administrator rồi chạy lại.' }
}
function Run-MySql([string] $exe, [string[]] $arguments) {
    & $exe @arguments
    if ($LASTEXITCODE -ne 0) { throw "$([IO.Path]::GetFileName($exe)) thất bại (mã $LASTEXITCODE)." }
}

Require-Admin
if (Get-Service -Name $ServiceName -ErrorAction SilentlyContinue) { throw "Service $ServiceName đã tồn tại. Kiểm tra trước khi chạy lại." }
foreach ($file in @($sourceMysql, $sourceDump, $sourceAdmin, $sourceServer)) { if (-not (Test-Path -LiteralPath $file)) { throw "Thiếu MySQL nguồn: $file" } }
if (Test-Path -LiteralPath $dataRoot) { throw "Đã có data directory đích: $dataRoot. Không ghi đè để bảo toàn dữ liệu." }

Step 'Kiểm tra MySQL nguồn'
$migrationCount = (& $sourceMysql --no-defaults --protocol=TCP --host=127.0.0.1 --port=$Port --user=root --batch --skip-column-names -e 'SELECT COUNT(*) FROM qlbh.migrations;' | Out-String).Trim()
if ($LASTEXITCODE -ne 0 -or $migrationCount -notmatch '^\d+$') { throw 'Không đọc được database qlbh ở MySQL nguồn.' }
Write-Host "QLBH có $migrationCount migration." -ForegroundColor Green

Step 'Sao lưu database'
New-Item -ItemType Directory -Force -Path $backupRoot | Out-Null
$dumpPath = Join-Path $backupRoot ('qlbh-before-mysql-service-'+(Get-Date -Format 'yyyyMMdd-HHmmss')+'.sql')
Run-MySql $sourceDump @('--no-defaults', '--protocol=TCP', '--host=127.0.0.1', "--port=$Port", '--user=root', '--single-transaction', '--routines', '--events', '--triggers', '--hex-blob', '--databases', 'qlbh', "--result-file=$dumpPath")
if ((Get-Item -LiteralPath $dumpPath).Length -lt 1024) { throw "Bản sao lưu quá nhỏ: $dumpPath" }
Write-Host "Đã sao lưu: $dumpPath" -ForegroundColor Green

Step 'Dừng MySQL cũ'
Run-MySql $sourceAdmin @('--no-defaults', '--protocol=TCP', '--host=127.0.0.1', "--port=$Port", '--user=root', 'shutdown')
for ($i = 0; $i -lt 20; $i++) {
    if (-not (Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue)) { break }
    Start-Sleep -Seconds 1
}
if (Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue) { throw "MySQL cũ vẫn nghe cổng $Port; không chuyển tiếp." }

try {
    Step 'Sao chép runtime MySQL độc lập'
    New-Item -ItemType Directory -Force -Path $RuntimeRoot | Out-Null
    & robocopy.exe $SourceRoot $RuntimeRoot /E /COPY:DAT /R:2 /W:1 /NFL /NDL /NJH /NJS /NP | Out-Null
    if ($LASTEXITCODE -ge 8) { throw "robocopy runtime MySQL thất bại (mã $LASTEXITCODE)." }
    if (-not (Test-Path -LiteralPath $runtimeServer)) { throw 'Runtime MySQL đích không có mysqld.exe.' }

    Step 'Khởi tạo dữ liệu và service'
    $ini = @"
[client]
port=$Port

[mysqld]
basedir=$($RuntimeRoot.Replace('\', '/'))
datadir=$($dataRoot.Replace('\', '/'))
port=$Port
bind-address=127.0.0.1
mysqlx=0
secure-file-priv=""
log-error=$((Join-Path $RuntimeRoot 'mysqld.log').Replace('\', '/'))
pid-file=$((Join-Path $RuntimeRoot 'mysqld.pid').Replace('\', '/'))
explicit_defaults_for_timestamp=1
"@
    [IO.File]::WriteAllText($configPath, $ini, [Text.UTF8Encoding]::new($false))
    & $runtimeServer "--defaults-file=$configPath" --initialize-insecure
    if ($LASTEXITCODE -ne 0) { throw "Khởi tạo MySQL mới thất bại (mã $LASTEXITCODE)." }
    & $runtimeServer --install $ServiceName "--defaults-file=$configPath"
    if ($LASTEXITCODE -ne 0) { throw "Không đăng ký được Windows Service $ServiceName (mã $LASTEXITCODE)." }
    Set-Service -Name $ServiceName -StartupType Automatic
    Start-Service -Name $ServiceName
    for ($i = 0; $i -lt 30; $i++) {
        if (Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue) { break }
        Start-Sleep -Seconds 1
    }
    if (-not (Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue)) { throw "Service mới không mở cổng $Port." }

    Step 'Khôi phục database qlbh'
    $import = '"'+$runtimeMysql+'" --no-defaults --protocol=TCP --host=127.0.0.1 --port='+$Port+' --user=root < "'+$dumpPath+'"'
    & cmd.exe /d /c $import
    if ($LASTEXITCODE -ne 0) { throw "Khôi phục database thất bại (mã $LASTEXITCODE)." }
    $restoredCount = (& $runtimeMysql --no-defaults --protocol=TCP --host=127.0.0.1 --port=$Port --user=root --batch --skip-column-names -e 'SELECT COUNT(*) FROM qlbh.migrations;' | Out-String).Trim()
    if ($restoredCount -ne $migrationCount) { throw "Số migration sau khôi phục không khớp: nguồn $migrationCount, mới $restoredCount." }
    Write-Host "Đã chuyển QLBH sang service $ServiceName, cổng $Port. Bản sao lưu: $dumpPath" -ForegroundColor Green
} catch {
    $failure = $_
    if (Get-Service -Name $ServiceName -ErrorAction SilentlyContinue) {
        Stop-Service -Name $ServiceName -Force -ErrorAction SilentlyContinue
        & $runtimeServer --remove $ServiceName 2>$null
    }
    if (-not (Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue) -and (Test-Path -LiteralPath $sourceConfig)) {
        Start-Process -FilePath $sourceServer -ArgumentList "--defaults-file=$sourceConfig" -WorkingDirectory $sourceBin -WindowStyle Hidden
        Write-Host 'Đã yêu cầu khởi động lại MySQL nguồn để giữ dịch vụ cũ hoạt động.' -ForegroundColor Yellow
    }
    Write-Host "Chuyển đổi chưa hoàn tất. Bản sao lưu vẫn ở $dumpPath" -ForegroundColor Red
    throw $failure
}
