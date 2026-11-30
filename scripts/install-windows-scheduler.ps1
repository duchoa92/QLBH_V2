param(
    [string] $TaskName = 'QLBH Laravel Scheduler',
    [string] $PhpPath,
    [string] $PhpIni
)

# Tạo Scheduled Task chạy "php artisan schedule:run" mỗi phút (sao lưu tự động, nhắc việc, dọn dữ liệu).
# Chạy bằng PowerShell "Run as administrator" để task chạy ngầm bằng SYSTEM (không hiện cửa sổ, chạy cả khi chưa đăng nhập).
$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$artisanPath = Join-Path $projectRoot 'artisan'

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
# php.exe của FrankenPHP KHÔNG tự nạp extension (pdo_mysql, mbstring...) nếu thiếu php.ini: phải truyền -c, nếu không schedule:run lỗi "could not find driver".
if (-not $PhpIni) {
    $stateFile = 'C:\ProgramData\QLBH\frankenphp\runtime.json'
    if (Test-Path $stateFile) { try { $PhpIni = (Get-Content -LiteralPath $stateFile -Raw | ConvertFrom-Json).php_ini } catch { } }
    if (-not $PhpIni) { $PhpIni = Join-Path (Split-Path $PhpPath -Parent) 'php.ini' }
}
$iniArg = if ($PhpIni -and (Test-Path -LiteralPath $PhpIni)) { '-c "{0}" ' -f $PhpIni } else { '' }
if (-not (Test-Path -LiteralPath $artisanPath -PathType Leaf)) { throw "Laravel artisan not found: $artisanPath" }

$isAdmin = ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)

# Parallel + giới hạn 10 phút: một lần chạy bị treo không được chặn các lần sau (IgnoreNew làm Task Scheduler trả mã 0x800710E0
# và website báo "lịch chạy nền chưa hoạt động"). Việc sao lưu/nhắc việc đã có khóa chống chạy trùng riêng trong Laravel.
# Dùng cmdlet thay vì schtasks.exe: schtasks mặc định KHÔNG chạy khi máy dùng pin và chỉ chạy khi đã đăng nhập.
$action = New-ScheduledTaskAction -Execute $PhpPath -Argument ('{0}"{1}" schedule:run' -f $iniArg, $artisanPath) -WorkingDirectory $projectRoot
$everyMinute = New-ScheduledTaskTrigger -Once -At (Get-Date).Date -RepetitionInterval (New-TimeSpan -Minutes 1) -RepetitionDuration (New-TimeSpan -Days 3650)
$atStartup = New-ScheduledTaskTrigger -AtStartup
$settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable `
    -MultipleInstances Parallel -ExecutionTimeLimit (New-TimeSpan -Minutes 10)

if ($isAdmin) {
    $principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
    Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger @($everyMinute, $atStartup) -Settings $settings -Principal $principal -Force | Out-Null
    Write-Output "Installed task '$TaskName' (SYSTEM, chạy ngầm mỗi phút, kể cả khi dùng pin hoặc chưa đăng nhập)."
} else {
    Write-Warning 'Không chạy bằng quyền Administrator: task chỉ chạy khi bạn đã đăng nhập Windows (và có thể hiện cửa sổ đen thoáng qua). Nên mở PowerShell bằng "Run as administrator" rồi chạy lại.'
    Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger $everyMinute -Settings $settings -Force | Out-Null
    Write-Output "Installed task '$TaskName' for current user."
}

# Chạy thử ngay và báo kết quả (0 = thành công).
Start-ScheduledTask -TaskName $TaskName
Start-Sleep -Seconds 8
$info = Get-ScheduledTaskInfo -TaskName $TaskName
if ($info.LastTaskResult -eq 0) {
    Write-Output 'OK: lịch chạy nền đã chạy thử thành công. Sau ~1 phút cảnh báo đỏ trên website sẽ biến mất.'
} else {
    Write-Warning ("Chạy thử trả về mã {0}. Thử tay để xem lỗi:  & '{1}' '{2}' schedule:run" -f $info.LastTaskResult, $PhpPath, $artisanPath)
}
# Kiểm tra thật: nhịp tim phải được ghi (không chỉ trạng thái Ready).
Push-Location $projectRoot
try {
    $hb = (& $PhpPath $(if ($iniArg) { @('-c', $PhpIni) } else { @() }) $artisanPath scheduler:status 2>&1 | Out-String).Trim()
    if ($hb -match '^\d+$' -and [int64]$hb -lt 180) { Write-Output 'OK: đã ghi nhịp tim lịch nền.' }
    else { Write-Warning "Chưa thấy nhịp tim lịch nền (kết quả: $hb). Kiểm tra storage\logs\laravel.log." }
} finally { Pop-Location }
Write-Output 'Bật "Tự động sao lưu" trong Cài đặt > Sao lưu & khôi phục để kích hoạt lịch sao lưu.'
Write-Output 'Máy phải đang bật (không ngủ) vào giờ hẹn; sao lưu dùng múi giờ đã chọn trong ứng dụng.'
