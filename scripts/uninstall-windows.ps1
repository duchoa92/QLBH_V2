[CmdletBinding()]
param()

$ErrorActionPreference = 'Continue'
$appRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$runtimeRoot = 'C:\ProgramData\QLBH'
$mysqlData = Join-Path $runtimeRoot 'mysql\data'
$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$preserveRoot = Join-Path 'C:\ProgramData\QLBH-Data' "uninstall-$stamp"
$script:PreserveFailures = @()

function Preserve-Path([string] $Source, [string] $Relative) {
    if (-not (Test-Path -LiteralPath $Source)) { return }
    $target = Join-Path $preserveRoot $Relative
    New-Item -ItemType Directory -Force -Path (Split-Path -Parent $target) | Out-Null
    if (Test-Path -LiteralPath $target) { $target += '-' + [guid]::NewGuid().ToString('N').Substring(0, 8) }
    try {
        Move-Item -LiteralPath $Source -Destination $target -Force -ErrorAction Stop
        Write-Host "Đã giữ dữ liệu: $target"
    } catch {
        $script:PreserveFailures += $Source
        Write-Warning "Không di chuyển được dữ liệu ${Source}: $($_.Exception.Message). Giữ nguyên để tránh mất dữ liệu."
    }
}

$principal = [Security.Principal.WindowsPrincipal] [Security.Principal.WindowsIdentity]::GetCurrent()
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    Write-Warning 'Không có quyền Administrator; chỉ Inno Setup mới gỡ được các thành phần còn lại.'
    exit 0
}

foreach ($name in @('QLBH FrankenPHP', 'QLBH Helper', 'QLBH Laravel Scheduler', 'QLBH Queue Worker', 'QLBH Camera Stack', 'QLBH Camera Intelligence')) {
    try { Stop-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue } catch { }
}
Get-ScheduledTask -ErrorAction SilentlyContinue | Where-Object { $_.TaskName -like 'QLBH*' } | ForEach-Object {
    try { Unregister-ScheduledTask -TaskName $_.TaskName -TaskPath $_.TaskPath -Confirm:$false -ErrorAction Stop } catch { Write-Warning "Không gỡ được tác vụ $($_.TaskName): $($_.Exception.Message)" }
}

$service = Get-Service -Name 'QLBHMySQL' -ErrorAction SilentlyContinue
if ($service) {
    try { Stop-Service -Name 'QLBHMySQL' -Force -ErrorAction SilentlyContinue } catch { }
    $mysqld = Join-Path $runtimeRoot 'mysql\bin\mysqld.exe'
    $ini = Join-Path $runtimeRoot 'mysql\my.ini'
    if ((Test-Path -LiteralPath $mysqld) -and (Test-Path -LiteralPath $ini)) {
        try { & $mysqld "--defaults-file=$ini" --remove QLBHMySQL 2>$null | Out-Null } catch { }
    }
    try { & sc.exe delete QLBHMySQL 2>$null | Out-Null } catch { }
}

$frankenRoot = Join-Path $runtimeRoot 'frankenphp'
Get-Process -ErrorAction SilentlyContinue | Where-Object {
    $_.Name -match '^(frankenphp|php|php-cgi|php-win|caddy|mysqld|python|mediamtx)$' -and $_.Path -and
    ($_.Path.StartsWith($frankenRoot + '\', [StringComparison]::OrdinalIgnoreCase) -or $_.Path.StartsWith($appRoot + '\', [StringComparison]::OrdinalIgnoreCase))
} | ForEach-Object { try { Stop-Process -Id $_.Id -Force -ErrorAction Stop } catch { } }

# Keep only application data and the local configuration needed to restore it.
$hasMysqlData = (Test-Path -LiteralPath $mysqlData) -and (Get-ChildItem -LiteralPath $mysqlData -Force -ErrorAction SilentlyContinue | Select-Object -First 1)
$storageData = Join-Path $appRoot 'storage\app'
$hasStorage = (Test-Path -LiteralPath $storageData) -and (Get-ChildItem -LiteralPath $storageData -Force -ErrorAction SilentlyContinue | Select-Object -First 1)
$hasEnv = Test-Path -LiteralPath (Join-Path $appRoot '.env')
$hasSqlite = @(Get-ChildItem -LiteralPath (Join-Path $appRoot 'database') -File -Include '*.sqlite', '*.sqlite3', '*.db' -ErrorAction SilentlyContinue)
if ($hasMysqlData -or $hasStorage -or $hasEnv -or $hasSqlite.Count -gt 0) {
    New-Item -ItemType Directory -Force -Path $preserveRoot | Out-Null
    Preserve-Path $mysqlData 'mysql-data'
    Preserve-Path $storageData 'storage-app'
    Preserve-Path (Join-Path $appRoot '.env') '.env'
    foreach ($dbFile in $hasSqlite) { Preserve-Path $dbFile.FullName (Join-Path 'sqlite' $dbFile.Name) }
    Write-Host "Dữ liệu được giữ tại: $preserveRoot"
}
if ($script:PreserveFailures.Count -gt 0) {
    Write-Error ('Chưa gỡ runtime để tránh mất dữ liệu. Kiểm tra các đường dẫn chưa di chuyển: ' + ($script:PreserveFailures -join ', '))
    exit 2
}

try { Remove-MpPreference -ExclusionPath $frankenRoot -ErrorAction SilentlyContinue } catch { }
try { Get-NetFirewallRule -DisplayName 'QLBH Web *' -ErrorAction SilentlyContinue | Remove-NetFirewallRule -ErrorAction SilentlyContinue } catch { }

# Runtime binaries/config/logs belong to QLBH. Preserved user data is outside this tree.
if (Test-Path -LiteralPath $runtimeRoot) {
    $resolved = [IO.Path]::GetFullPath($runtimeRoot)
    if ($resolved -eq 'C:\ProgramData\QLBH') {
        Remove-Item -LiteralPath $resolved -Recurse -Force -ErrorAction Stop
    }
}
Write-Host 'Đã dừng và gỡ các tác vụ, service và runtime riêng của QLBH.'
