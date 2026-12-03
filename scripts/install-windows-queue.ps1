param(
    [string] $TaskName = 'QLBH Queue Worker',
    [string] $PhpPath,
    [string] $PhpIni,
    [switch] $Remove
)

# Tạo Scheduled Task chạy "php artisan queue:work" nền để các việc nặng (hiện tại: xuất sản phẩm ra Excel/zip ảnh)
# không chạy ngay trong request của web nữa. Cài xong script đổi QUEUE_CONNECTION=database trong .env;
# gỡ (-Remove) thì trả về QUEUE_CONNECTION=sync để việc vẫn chạy được khi không còn worker.
# Chạy bằng PowerShell "Run as administrator" để worker chạy ngầm bằng SYSTEM (không hiện cửa sổ, chạy cả khi chưa đăng nhập).
$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$artisanPath = Join-Path $projectRoot 'artisan'
$envPath = Join-Path $projectRoot '.env'

function Set-EnvLine([string] $Key, [string] $Value) {
    if (-not (Test-Path -LiteralPath $envPath)) { throw "Không thấy file .env: $envPath" }
    $text = [IO.File]::ReadAllText($envPath)
    $pattern = '(?m)^' + [regex]::Escape($Key) + '\s*=.*$'
    if ($text -match $pattern) { $text = [regex]::Replace($text, $pattern, ($Key + '=' + $Value)) }
    else { $text = $text.TrimEnd() + "`r`n$Key=$Value`r`n" }
    [IO.File]::WriteAllText($envPath, $text, [Text.UTF8Encoding]::new($false))
}

if (-not $PhpPath) {
    $phpCommand = Get-Command php -ErrorAction SilentlyContinue
    if ($phpCommand) { $PhpPath = $phpCommand.Source }
    else {
        $stateFile = 'C:\ProgramData\QLBH\frankenphp\runtime.json'
        if (Test-Path $stateFile) {
            $candidate = (Get-Content -LiteralPath $stateFile -Raw | ConvertFrom-Json).php_cli
            if ($candidate -and (Test-Path -LiteralPath $candidate)) { $PhpPath = $candidate }
        }
        if (-not $PhpPath) { throw 'Không tìm thấy PHP của FrankenPHP. Chạy scripts\install-windows-frankenphp.ps1 trước hoặc truyền -PhpPath.' }
    }
}
if (-not (Test-Path -LiteralPath $PhpPath -PathType Leaf)) { throw "PHP CLI not found: $PhpPath" }
# php.exe của FrankenPHP KHÔNG tự nạp extension nếu thiếu php.ini: phải truyền -c.
if (-not $PhpIni) {
    $stateFile = 'C:\ProgramData\QLBH\frankenphp\runtime.json'
    if (Test-Path $stateFile) { try { $PhpIni = (Get-Content -LiteralPath $stateFile -Raw | ConvertFrom-Json).php_ini } catch { } }
    if (-not $PhpIni) { $PhpIni = Join-Path (Split-Path $PhpPath -Parent) 'php.ini' }
}
$iniArgs = if ($PhpIni -and (Test-Path -LiteralPath $PhpIni)) { @('-c', $PhpIni) } else { @() }
if (-not (Test-Path -LiteralPath $artisanPath -PathType Leaf)) { throw "Laravel artisan not found: $artisanPath" }

function Invoke-Artisan([string[]] $ArtisanArgs) {
    Push-Location $projectRoot
    try { $out = & $PhpPath @iniArgs $artisanPath @ArtisanArgs 2>&1 | Out-String; return [pscustomobject]@{ Code = $LASTEXITCODE; Out = $out.Trim() } }
    finally { Pop-Location }
}

$isAdmin = ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)

if ($Remove) {
    # 1) Việc mới chạy thẳng trong request như trước. 2) Xử lý nốt việc còn tồn rồi mới gỡ worker.
    Set-EnvLine 'QUEUE_CONNECTION' 'sync'
    [void](Invoke-Artisan @('config:clear', '--no-interaction'))
    if (Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue) {
        $drain = Invoke-Artisan @('queue:work', 'database', '--stop-when-empty', '--tries=1', '--timeout=900', '--max-time=900', '--no-interaction')
        if ($drain.Out) { Write-Output $drain.Out }
        Stop-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
        Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false
        Write-Output "Đã gỡ tác vụ '$TaskName' và đặt QUEUE_CONNECTION=sync."
    } else {
        Write-Output "Không có tác vụ '$TaskName'. Đã đặt QUEUE_CONNECTION=sync."
    }
    return
}

# Bảng jobs phải có trước khi chuyển sang queue database, nếu không web báo lỗi khi xuất file.
$ms = Invoke-Artisan @('migrate:status', '--no-interaction')
if ($ms.Code -ne 0) { throw ('Không đọc được trạng thái migration, chưa cài worker: ' + $ms.Out) }
if (($ms.Out -split "`r?`n" | Where-Object { $_ -match 'create_jobs_table' -and $_ -match 'Ran' }).Count -eq 0) {
    throw 'Chưa có bảng jobs trong CSDL. Chạy migrate (Bảo trì > Migrate) rồi cài lại worker.'
}

# Truyền thẳng "database" để worker không phụ thuộc QUEUE_CONNECTION trong .env.
# --tries=1: khớp $tries của job. --timeout=900: khớp job xuất sản phẩm. --max-time=3600: worker tự thoát mỗi giờ để giải phóng bộ nhớ,
# trigger lặp 5 phút (IgnoreNew) tự bật lại. Worker KHÔNG tự nạp lại code mới: sau khi cập nhật mã nguồn phải "Khởi động lại tác vụ nền" trong Manager.
$argLine = ((@($iniArgs | ForEach-Object { '"{0}"' -f $_ })) + ('"{0}"' -f $artisanPath) + 'queue:work database --sleep=3 --tries=1 --timeout=900 --max-time=3600 --no-interaction') -join ' '
$action = New-ScheduledTaskAction -Execute $PhpPath -Argument $argLine -WorkingDirectory $projectRoot
$atStartup = New-ScheduledTaskTrigger -AtStartup
$repeat = New-ScheduledTaskTrigger -Once -At (Get-Date).Date -RepetitionInterval (New-TimeSpan -Minutes 5) -RepetitionDuration (New-TimeSpan -Days 3650)
$settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable `
    -MultipleInstances IgnoreNew -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 3 -RestartInterval (New-TimeSpan -Minutes 1)

if ($isAdmin) {
    $principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
    Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger @($atStartup, $repeat) -Settings $settings -Principal $principal -Force | Out-Null
    Write-Output "Installed task '$TaskName' (SYSTEM, chạy ngầm, tự bật lại nếu dừng)."
} else {
    Write-Warning 'Không chạy bằng quyền Administrator: worker chỉ chạy khi bạn đã đăng nhập Windows. Nên mở PowerShell bằng "Run as administrator" rồi chạy lại.'
    Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger $repeat -Settings $settings -Force | Out-Null
    Write-Output "Installed task '$TaskName' for current user."
}

Stop-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
Start-ScheduledTask -TaskName $TaskName
Start-Sleep -Seconds 4
$state = (Get-ScheduledTask -TaskName $TaskName).State
if ("$state" -ne 'Running') {
    # Chưa chạy được thì KHÔNG chuyển sang queue database, tránh việc xuất file nằm chờ mãi.
    Write-Warning "Worker chưa chạy (trạng thái: $state). Giữ nguyên QUEUE_CONNECTION. Thử tay: & '$PhpPath' $argLine"
    exit 1
}

Set-EnvLine 'QUEUE_CONNECTION' 'database'
[void](Invoke-Artisan @('config:clear', '--no-interaction'))
Write-Output 'OK: worker đang chạy, QUEUE_CONNECTION=database. Xuất sản phẩm giờ chạy nền, web không bị chiếm khi xuất file lớn.'
