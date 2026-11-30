<# Kiểm tra QLBH chạy bằng FrankenPHP trên Windows. #>
[CmdletBinding()]
param()
$ErrorActionPreference = 'Continue'
$stateFile = 'C:\ProgramData\QLBH\frankenphp\runtime.json'
$problems = 0
function Ok($text) { Write-Host "  ✓ $text" -ForegroundColor Green }
function Bad($text) { $script:problems++; Write-Host "  ✗ $text" -ForegroundColor Red }
function Warn($text) { Write-Host "  ! $text" -ForegroundColor Yellow }
if (-not (Test-Path $stateFile)) { Bad 'Chưa có cấu hình FrankenPHP. Chạy scripts\install-windows-frankenphp.ps1.'; exit 1 }
$state = Get-Content $stateFile -Raw | ConvertFrom-Json
if (Test-Path $state.runtime) { Ok "Có FrankenPHP: $($state.runtime)" } else { Bad 'Không tìm thấy frankenphp.exe.' }
$task = Get-ScheduledTask -TaskName 'QLBH FrankenPHP' -ErrorAction SilentlyContinue
if ($task) { Ok "Tác vụ QLBH FrankenPHP: $($task.State)" } else { Warn 'Chưa tạo tác vụ tự chạy. Dùng -InstallStartupTask khi cài production.' }
try {
    $result = & curl.exe --noproxy '*' --max-time 8 -sS -o NUL -w '%{http_code} %{time_total}' "http://127.0.0.1:$($state.port)/"
    $parts = $result -split ' '
    if ($parts[0] -in '200','302') { Ok "Website trả HTTP $($parts[0]) trong $($parts[1]) giây" } else { Bad "Website không phản hồi đúng: $result" }
} catch { Bad "Không kết nối được FrankenPHP: $($_.Exception.Message)" }
if ($problems) { exit 1 }
