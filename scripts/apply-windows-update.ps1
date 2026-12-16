[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string] $PackagePath,
    [Parameter(Mandatory = $true)][string] $OperationId,
    [string] $TaskName = ''
)

$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$updateRoot = Join-Path $projectRoot 'storage\app\software-updates'
$jobsRoot = Join-Path $updateRoot 'jobs'
$statusPath = Join-Path $jobsRoot "$OperationId.json"
$runtimeState = 'C:\ProgramData\QLBH\frankenphp\runtime.json'
$webTaskName = 'QLBH FrankenPHP'
$stageRoot = Join-Path $updateRoot "stage-$OperationId"
$backupRoot = Join-Path $updateRoot "backups\$OperationId"
$taskStopped = $false
$updateMutex = $null
$packageCleanupPath = $null
$runtimeRoot = $null

function Write-UpdateStatus([string] $State, [string] $Message, [int] $Percent) {
    $payload = [ordered]@{ state = $State; message = $Message; percent = $Percent; updated_at = (Get-Date).ToString('o') } | ConvertTo-Json
    $tempPath = "$statusPath.tmp"
    [IO.File]::WriteAllText($tempPath, $payload, [Text.UTF8Encoding]::new($false))
    Move-Item -LiteralPath $tempPath -Destination $statusPath -Force
}

function Assert-SafeZip([string] $ZipPath, [string] $Destination) {
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    $root = [IO.Path]::GetFullPath($Destination).TrimEnd('\') + '\'
    $archive = [IO.Compression.ZipFile]::OpenRead($ZipPath)
    try {
        foreach ($entry in $archive.Entries) {
            $name = $entry.FullName.Replace('/', '\')
            if ([IO.Path]::IsPathRooted($name) -or $name -match '(^|\\)\.\.(\\|$)') { throw "Gói ZIP có đường dẫn không an toàn: $($entry.FullName)" }
            $unixMode = ($entry.ExternalAttributes -shr 16) -band 0xF000
            if ($unixMode -eq 0xA000) { throw "Không chấp nhận symbolic link trong gói ZIP: $($entry.FullName)" }
            $target = [IO.Path]::GetFullPath((Join-Path $Destination $name))
            if (-not $target.StartsWith($root, [StringComparison]::OrdinalIgnoreCase)) { throw "Gói ZIP thoát khỏi thư mục giải nén: $($entry.FullName)" }
        }

        # Stage is freshly created, so files must not overwrite one another.
        # Extract entry streams directly to avoid framework overload differences
        # where a Boolean is interpreted as the ZIP filename Encoding argument.
        foreach ($entry in $archive.Entries) {
            $name = $entry.FullName.Replace('/', '\')
            $target = [IO.Path]::GetFullPath((Join-Path $Destination $name))
            if ([string]::IsNullOrEmpty($entry.Name)) {
                New-Item -ItemType Directory -Force -Path $target | Out-Null
                continue
            }

            $parent = Split-Path -Parent $target
            New-Item -ItemType Directory -Force -Path $parent | Out-Null
            $inputStream = $entry.Open()
            try {
                $outputStream = [IO.File]::Open($target, [IO.FileMode]::CreateNew, [IO.FileAccess]::Write, [IO.FileShare]::None)
                try { $inputStream.CopyTo($outputStream) }
                finally { $outputStream.Dispose() }
            } finally { $inputStream.Dispose() }
        }
    } finally { $archive.Dispose() }
}

function Sync-Directory([string] $Source, [string] $Destination, [string[]] $ExcludeDirectories = @()) {
    New-Item -ItemType Directory -Force -Path $Destination | Out-Null
    $arguments = @($Source, $Destination, '/MIR', '/COPY:DAT', '/DCOPY:DAT', '/R:2', '/W:1', '/NFL', '/NDL', '/NJH', '/NJS', '/NP')
    if ($ExcludeDirectories.Count -gt 0) { $arguments += @('/XD') + $ExcludeDirectories }
    & robocopy.exe @arguments | Out-Null
    if ($LASTEXITCODE -ge 8) { throw "Không đồng bộ được thư mục runtime: $Source (mã robocopy $LASTEXITCODE)." }
}

function Test-LocalPort([int] $Port) {
    $client = [Net.Sockets.TcpClient]::new()
    try {
        $pending = $client.BeginConnect('127.0.0.1', $Port, $null, $null)
        $waitHandle = $pending.AsyncWaitHandle
        if (-not $waitHandle.WaitOne(1000)) { return $false }
        $client.EndConnect($pending)
        return $true
    } catch { return $false }
    finally {
        if ($waitHandle) { $waitHandle.Dispose() }
        $client.Dispose()
    }
}

function Wait-WebPort([int] $Port, [int] $Seconds = 45) {
    for ($second = 0; $second -lt $Seconds; $second++) {
        if (Test-LocalPort $Port) { return $true }
        Start-Sleep -Seconds 1
    }
    return $false
}

try {
    if ($OperationId -notmatch '^[0-9a-fA-F-]{36}$') { throw 'Mã tác vụ cập nhật không hợp lệ.' }
    $packageFullPath = [IO.Path]::GetFullPath($PackagePath)
    $packagePrefix = [IO.Path]::GetFullPath((Join-Path $updateRoot 'packages')) + '\'
    if (-not $packageFullPath.StartsWith($packagePrefix, [StringComparison]::OrdinalIgnoreCase) -or [IO.Path]::GetExtension($packageFullPath) -ne '.zip') {
        throw 'Gói Windows phải là ZIP đã tải lên mục cập nhật.'
    }
    $packageCleanupPath = $packageFullPath
    $identity = [Security.Principal.WindowsPrincipal] [Security.Principal.WindowsIdentity]::GetCurrent()
    if (-not $identity.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Tác vụ cập nhật Windows cần chạy với quyền Administrator.' }
    $updateMutex = [Threading.Mutex]::new($false, 'Global\QLBH-WebUpdate')
    if (-not $updateMutex.WaitOne(0)) { throw 'Đã có một tác vụ cập nhật Windows khác đang chạy.' }
    Get-ChildItem -LiteralPath $updateRoot -Directory -Filter 'stage-*' -ErrorAction SilentlyContinue |
        Where-Object { $_.FullName -ne $stageRoot } |
        Remove-Item -Recurse -Force -ErrorAction SilentlyContinue
    $packagesRoot = Join-Path $updateRoot 'packages'
    Get-ChildItem -LiteralPath $packagesRoot -File -Filter '*.zip' -ErrorAction SilentlyContinue |
        Where-Object { $_.FullName -ne $packageCleanupPath -and $_.LastWriteTimeUtc -lt [DateTime]::UtcNow.AddDays(-1) } |
        Remove-Item -Force -ErrorAction SilentlyContinue
    if (-not (Test-Path -LiteralPath $runtimeState)) { throw 'Không tìm thấy cấu hình FrankenPHP; hãy chạy QLBH Manager kiểm tra máy chủ trước.' }
    $runtime = Get-Content -LiteralPath $runtimeState -Raw | ConvertFrom-Json
    if (-not (Test-Path -LiteralPath $runtime.php_cli)) { throw 'Không tìm thấy PHP CLI của FrankenPHP.' }

    Write-UpdateStatus 'running' 'Đang kiểm tra và giải nén ZIP...' 10
    if (Test-Path -LiteralPath $stageRoot) { Remove-Item -LiteralPath $stageRoot -Recurse -Force }
    New-Item -ItemType Directory -Force -Path $stageRoot | Out-Null
    Assert-SafeZip $packageFullPath $stageRoot
    $sourceRoot = Get-ChildItem -LiteralPath $stageRoot -Directory -Recurse | Where-Object { Test-Path (Join-Path $_.FullName 'artisan') } | Select-Object -First 1
    if ($sourceRoot) { $sourceRoot = $sourceRoot.FullName } else { $sourceRoot = $stageRoot }
    foreach ($required in @('artisan', 'composer.json', 'composer.lock', 'public\build\manifest.json', 'app', 'routes')) {
        if (-not (Test-Path -LiteralPath (Join-Path $sourceRoot $required))) { throw "Gói cập nhật thiếu thành phần cần thiết: $required" }
    }
    if (-not (Test-Path -LiteralPath (Join-Path $sourceRoot 'vendor\autoload.php'))) {
        $installedVendor = Join-Path $projectRoot 'vendor\autoload.php'
        if (-not (Test-Path -LiteralPath $installedVendor)) {
            throw 'Gói thiếu vendor\autoload.php và máy này chưa có thư viện Composer hiện tại. Hãy tải gói runtime Windows đầy đủ có kèm vendor/.'
        }
        $installedLockPath = Join-Path $projectRoot 'composer.lock'
        if (-not (Test-Path -LiteralPath $installedLockPath)) {
            throw 'Gói thiếu vendor\autoload.php và máy này không có composer.lock để xác nhận có thể dùng lại thư viện hiện tại. Hãy tải gói Windows đầy đủ có kèm vendor/.'
        }
        $packageLockHash = (Get-FileHash -LiteralPath (Join-Path $sourceRoot 'composer.lock') -Algorithm SHA256).Hash
        $installedLockHash = (Get-FileHash -LiteralPath $installedLockPath -Algorithm SHA256).Hash
        if ($packageLockHash -ne $installedLockHash) {
            throw 'Gói cập nhật không có vendor\autoload.php và composer.lock khác bản đang cài. Hãy tải gói Windows đầy đủ có kèm vendor/.'
        }
    }

    Write-UpdateStatus 'running' 'Đang dừng web để thay mã...' 25
    Stop-ScheduledTask -TaskName $webTaskName -ErrorAction SilentlyContinue
    $taskStopped = $true
    $runtimeRoot = Split-Path (Split-Path $runtime.runtime -Parent) -Parent
    Get-CimInstance Win32_Process -Filter "Name = 'frankenphp.exe'" -ErrorAction SilentlyContinue | Where-Object {
        $_.ExecutablePath -and $_.ExecutablePath.StartsWith($runtimeRoot, [StringComparison]::OrdinalIgnoreCase)
    } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
    for ($wait = 0; $wait -lt 30; $wait++) {
        $stillRunning = Get-CimInstance Win32_Process -Filter "Name = 'frankenphp.exe'" -ErrorAction SilentlyContinue | Where-Object {
            $_.ExecutablePath -and $_.ExecutablePath.StartsWith($runtimeRoot, [StringComparison]::OrdinalIgnoreCase)
        }
        if (-not $stillRunning) { break }
        Start-Sleep -Seconds 1
    }
    if ($stillRunning) { throw 'Không dừng được FrankenPHP trước khi thay mã.' }

    New-Item -ItemType Directory -Force -Path $backupRoot | Out-Null
    $copyDirs = @('app', 'bootstrap', 'config', 'database', 'lang', 'public', 'routes', 'vendor')
    foreach ($folder in $copyDirs) {
        $from = Join-Path $projectRoot $folder
        if (Test-Path -LiteralPath $from) { Copy-Item -LiteralPath $from -Destination $backupRoot -Recurse -Force }
    }
    foreach ($file in @('artisan', 'composer.json', 'composer.lock', 'release.json')) {
        $from = Join-Path $projectRoot $file
        if (Test-Path -LiteralPath $from) { Copy-Item -LiteralPath $from -Destination $backupRoot -Force }
    }
    $oldViews = Join-Path $projectRoot 'resources\views'
    if (Test-Path -LiteralPath $oldViews) {
        $viewBackup = Join-Path $backupRoot 'resources\views'
        New-Item -ItemType Directory -Force -Path (Split-Path $viewBackup -Parent) | Out-Null
        Copy-Item -LiteralPath $oldViews -Destination $viewBackup -Recurse -Force
    }
    $oldUpdaterScript = Join-Path $projectRoot 'scripts\apply-windows-update.ps1'
    if (Test-Path -LiteralPath $oldUpdaterScript) {
        $scriptBackup = Join-Path $backupRoot 'scripts'
        New-Item -ItemType Directory -Force -Path $scriptBackup | Out-Null
        Copy-Item -LiteralPath $oldUpdaterScript -Destination $scriptBackup -Force
    }

    Write-UpdateStatus 'running' 'Đang cài các tệp runtime mới, giữ nguyên .env và storage...' 45
    foreach ($folder in $copyDirs) {
        $from = Join-Path $sourceRoot $folder
        if (-not (Test-Path -LiteralPath $from)) { continue }
        if ($folder -eq 'bootstrap') {
            Sync-Directory $from (Join-Path $projectRoot 'bootstrap') @((Join-Path $projectRoot 'bootstrap\cache'))
        } elseif ($folder -eq 'public') {
            Sync-Directory $from (Join-Path $projectRoot 'public') @((Join-Path $projectRoot 'public\hot'), (Join-Path $projectRoot 'public\certs'), (Join-Path $projectRoot 'public\storage'))
        } else {
            Sync-Directory $from (Join-Path $projectRoot $folder)
        }
    }
    $viewsSource = Join-Path $sourceRoot 'resources\views'
    if (Test-Path -LiteralPath $viewsSource) {
        New-Item -ItemType Directory -Force -Path (Join-Path $projectRoot 'resources') | Out-Null
        $viewsTarget = Join-Path $projectRoot 'resources\views'
        New-Item -ItemType Directory -Force -Path $viewsTarget | Out-Null
        Sync-Directory $viewsSource $viewsTarget
    }
    $scriptsSource = Join-Path $sourceRoot 'scripts\apply-windows-update.ps1'
    if (Test-Path -LiteralPath $scriptsSource) { Copy-Item -LiteralPath $scriptsSource -Destination (Join-Path $projectRoot 'scripts') -Force }
    foreach ($file in @('artisan', 'composer.json', 'composer.lock', 'release.json')) {
        $from = Join-Path $sourceRoot $file
        if (Test-Path -LiteralPath $from) { Copy-Item -LiteralPath $from -Destination $projectRoot -Force }
    }

    Write-UpdateStatus 'running' 'Đang cập nhật cơ sở dữ liệu và xóa cache...' 70
    Push-Location $projectRoot
    try {
        & $runtime.php_cli -c $runtime.php_ini artisan migrate --force --no-interaction
        if ($LASTEXITCODE -ne 0) { throw "Migration thất bại (mã $LASTEXITCODE)." }
        & $runtime.php_cli -c $runtime.php_ini artisan optimize:clear
        if ($LASTEXITCODE -ne 0) { throw "Không xóa được cache Laravel (mã $LASTEXITCODE)." }
    } finally { Pop-Location }

    Write-UpdateStatus 'running' 'Đang khởi động lại web...' 90
    Start-ScheduledTask -TaskName $webTaskName
    if (-not (Wait-WebPort ([int] $runtime.port))) { throw "Tác vụ web đã được gọi nhưng cổng $($runtime.port) không mở sau 45 giây. Xem storage\logs\web-service.log và frankenphp-error.log." }
    $taskStopped = $false
    Write-UpdateStatus 'success' 'Cập nhật thành công. Dữ liệu cửa hàng và cấu hình máy chủ được giữ nguyên.' 100
} catch {
    $message = $_.Exception.Message
    if ($taskStopped) {
        Stop-ScheduledTask -TaskName $webTaskName -ErrorAction SilentlyContinue
        if ($runtimeRoot) { Get-CimInstance Win32_Process -Filter "Name = 'frankenphp.exe'" -ErrorAction SilentlyContinue | Where-Object {
            $_.ExecutablePath -and $_.ExecutablePath.StartsWith($runtimeRoot, [StringComparison]::OrdinalIgnoreCase)
        } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue } }
    }
    try {
        if (Test-Path -LiteralPath $backupRoot) {
            foreach ($folder in @('app', 'bootstrap', 'config', 'database', 'lang', 'public', 'routes', 'vendor')) {
                $from = Join-Path $backupRoot $folder
                if (-not (Test-Path -LiteralPath $from)) { continue }
                $destination = Join-Path $projectRoot $folder
                if ($folder -eq 'bootstrap') {
                    Sync-Directory $from $destination @((Join-Path $destination 'cache'))
                } elseif ($folder -eq 'public') {
                    Sync-Directory $from $destination @((Join-Path $destination 'hot'), (Join-Path $destination 'certs'), (Join-Path $destination 'storage'))
                } else {
                    Sync-Directory $from $destination
                }
            }
            foreach ($file in @('artisan', 'composer.json', 'composer.lock', 'release.json')) {
                $from = Join-Path $backupRoot $file
                if (Test-Path -LiteralPath $from) { Copy-Item -LiteralPath $from -Destination $projectRoot -Force }
            }
            $viewBackup = Join-Path $backupRoot 'resources\views'
            if (Test-Path -LiteralPath $viewBackup) {
                $viewsTarget = Join-Path $projectRoot 'resources\views'
                if (Test-Path -LiteralPath $viewsTarget) { Remove-Item -LiteralPath $viewsTarget -Recurse -Force }
                Sync-Directory $viewBackup $viewsTarget
            }
            $scriptBackup = Join-Path $backupRoot 'scripts\apply-windows-update.ps1'
            if (Test-Path -LiteralPath $scriptBackup) { Copy-Item -LiteralPath $scriptBackup -Destination (Join-Path $projectRoot 'scripts') -Force }
            $php = if (Test-Path -LiteralPath $runtimeState) { (Get-Content -LiteralPath $runtimeState -Raw | ConvertFrom-Json).php_cli } else { $null }
            if ($php) { Push-Location $projectRoot; try { & $php artisan optimize:clear | Out-Null } finally { Pop-Location } }
        }
    } catch { $message += ' Khôi phục mã dự phòng gặp lỗi: ' + $_.Exception.Message }
    if ($taskStopped) {
        try {
            Start-ScheduledTask -TaskName $webTaskName
            $port = if (Test-Path -LiteralPath $runtimeState) { [int] (Get-Content -LiteralPath $runtimeState -Raw | ConvertFrom-Json).port } else { 0 }
            if ($port -gt 0 -and -not (Wait-WebPort $port)) { $message += " Web cũ cũng chưa mở cổng $port sau khi khôi phục." }
        } catch { $message += ' Không khởi động lại được tác vụ web sau khôi phục.' }
    }
    try { Write-UpdateStatus 'failed' $message 100 } catch { }
} finally {
    if (Test-Path -LiteralPath $stageRoot) { Remove-Item -LiteralPath $stageRoot -Recurse -Force -ErrorAction SilentlyContinue }
    if ($packageCleanupPath -and (Test-Path -LiteralPath $packageCleanupPath)) { Remove-Item -LiteralPath $packageCleanupPath -Force -ErrorAction SilentlyContinue }
    if ($TaskName) { Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false -ErrorAction SilentlyContinue }
    if ($updateMutex) { try { $updateMutex.ReleaseMutex() } catch { }; $updateMutex.Dispose() }
}
