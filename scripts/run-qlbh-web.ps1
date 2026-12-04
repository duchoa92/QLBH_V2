<#
    Chạy FrankenPHP cho QLBH như một dịch vụ nền bền vững (được tác vụ "QLBH FrankenPHP" gọi lúc Windows khởi động, chạy bằng SYSTEM).
    Mỗi lần (khởi động lại) nó làm đủ các việc mà chạy tay thường tự có sẵn:
      - chờ mạng có IP (tối đa 60 giây lúc mới bật máy), không bắt buộc phải có mạng;
      - ghi lại Caddyfile theo đúng IP LAN hiện tại (chứng chỉ HTTPS gắn theo IP, đổi mạng là IP đổi);
      - đặt PHPRC để PHP luôn nạp đúng php.ini của QLBH (tài khoản SYSTEM không có biến môi trường của người dùng);
      - đồng bộ APP_URL theo IP mới (chỉ khi APP_URL đang là địa chỉ IP);
      - theo dõi IP: đổi mạng thì tự khởi động lại FrankenPHP; FrankenPHP thoát thì tự bật lại.
    Nhật ký: storage\logs\web-service.log (và frankenphp-error.log).
#>
[CmdletBinding()]
param()
$ErrorActionPreference = 'Continue'
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
. (Join-Path $PSScriptRoot 'qlbh-caddy-lib.ps1')
$logDir = Join-Path $projectRoot 'storage\logs'
New-Item -ItemType Directory -Force -Path $logDir | Out-Null
$svcLog = Join-Path $logDir 'web-service.log'
$errLog = Join-Path $logDir 'frankenphp-error.log'
$outLog = Join-Path $logDir 'frankenphp-out.log'

function WLog([string] $Text) {
    try {
        if ((Test-Path -LiteralPath $svcLog) -and (Get-Item -LiteralPath $svcLog).Length -gt 2MB) { Move-Item -LiteralPath $svcLog -Destination ($svcLog + '.old') -Force }
        Add-Content -LiteralPath $svcLog -Value ('{0:yyyy-MM-dd HH:mm:ss}  {1}' -f (Get-Date), $Text) -Encoding UTF8
    } catch { }
}
function Get-IpSignature { return ((@(Get-QlbhLanIPv4) | Sort-Object) -join ',') }

# APP_URL theo IP hiện tại. Chỉ sửa khi APP_URL đang là địa chỉ IP (không đụng tới tên miền / địa chỉ ts.net của truy cập từ xa).
function Sync-AppUrl($State, [string[]] $Ips) {
    try {
        $envFile = Join-Path $projectRoot '.env'
        if (-not $Ips.Count -or -not (Test-Path -LiteralPath $envFile)) { return }
        $text = [IO.File]::ReadAllText($envFile)
        $m = [regex]::Match($text, '(?m)^APP_URL\s*=\s*(.*?)\s*$')
        $old = if ($m.Success) { $m.Groups[1].Value.Trim().Trim('"', "'") } else { '' }
        if ($old -and $old -notmatch '^https?://(\d{1,3}\.){3}\d{1,3}(:\d+)?/?$' -and $old -notmatch '^https?://(localhost|127\.0\.0\.1)') { return }
        $ip = $Ips[0]; $port = [int] $State.port
        $want = if ($port -eq 80) { if ($State.https) { "https://$ip" } else { "http://$ip" } } else { "http://${ip}:$port" }
        if ($old -eq $want) { return }
        if ($m.Success) { $text = [regex]::Replace($text, '(?m)^APP_URL\s*=.*$', ('APP_URL=' + $want)) } else { $text = $text.TrimEnd() + "`r`nAPP_URL=$want`r`n" }
        [IO.File]::WriteAllText($envFile, $text, [Text.UTF8Encoding]::new($false))
        $cache = Join-Path $projectRoot 'bootstrap\cache\config.php'
        if (Test-Path -LiteralPath $cache) { Remove-Item -LiteralPath $cache -Force -ErrorAction SilentlyContinue }
        WLog "Đã đổi APP_URL: '$old' -> '$want'"
    } catch { WLog ('Không đổi được APP_URL: ' + $_.Exception.Message) }
}

WLog '=== Dịch vụ web QLBH bắt đầu ==='
$first = $true; $fails = 0
while ($true) {
    try {
        $state = Get-QlbhState
        if (-not $state -or -not $state.runtime -or -not (Test-Path -LiteralPath $state.runtime)) {
            WLog 'Thiếu cấu hình hoặc frankenphp.exe (runtime.json). Chờ 30 giây rồi thử lại.'; Start-Sleep -Seconds 30; continue
        }
        $ips = @(Get-QlbhLanIPv4)
        if ($first) { $waited = 0; while (-not $ips.Count -and $waited -lt 60) { Start-Sleep -Seconds 3; $waited += 3; $ips = @(Get-QlbhLanIPv4) } }
        $first = $false

        # Dọn tiến trình frankenphp cũ còn sót (giữ cổng) rồi kiểm tra cổng có bị chương trình khác chiếm không.
        Get-Process -Name frankenphp -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
        Start-Sleep -Milliseconds 800
        $busy = @(Get-NetTCPConnection -State Listen -LocalPort ([int] $state.port) -ErrorAction SilentlyContinue)
        if ($busy.Count) {
            $own = try { (Get-Process -Id $busy[0].OwningProcess -ErrorAction Stop).ProcessName } catch { "PID $($busy[0].OwningProcess)" }
            WLog "Cổng $($state.port) đang bị '$own' chiếm. Chờ 15 giây rồi thử lại."; Start-Sleep -Seconds 15; continue
        }

        $https = Write-QlbhCaddyfile -ProjectRoot $projectRoot -Port ([int] $state.port) -Https ([bool] $state.https) -HttpsPort ([int] $state.https_port) -ConfigRoot (Split-Path $state.caddyfile -Parent)
        try { Set-QlbhState @{ https_ips = @($https.ips); updated_at = (Get-Date).ToString('o') } } catch { }
        $fwPorts = @([int] $state.port); if ($https.enabled) { $fwPorts += [int] $https.port }
        try { [void](Ensure-QlbhFirewall -Ports $fwPorts) } catch { }
        Sync-AppUrl $state @($https.ips)

        if ($state.php_ini) { $env:PHPRC = (Split-Path $state.php_ini -Parent) }
        $sig = Get-IpSignature
        $p = Start-Process -FilePath $state.runtime -ArgumentList @('run', '--config', ('"{0}"' -f $state.caddyfile)) -WorkingDirectory (Split-Path $state.runtime -Parent) `
            -WindowStyle Hidden -RedirectStandardError $errLog -RedirectStandardOutput $outLog -PassThru
        $null = $p.Handle
        $started = Get-Date
        WLog ("FrankenPHP chạy (PID {0}, cổng {1}, IP: {2})" -f $p.Id, $state.port, $(if ($sig) { $sig } else { 'chưa có mạng' }))

        $restartForNet = $false
        while (-not $p.HasExited) {
            Start-Sleep -Seconds 10
            $now = Get-IpSignature
            # Mất mạng tạm thời (rỗng) thì giữ nguyên; có IP khác trước đó thì ghi lại Caddyfile và chạy lại.
            if ($now -and $now -ne $sig) {
                WLog "Đổi mạng: IP '$sig' -> '$now'. Khởi động lại FrankenPHP."
                $restartForNet = $true
                try { $p.Kill() } catch { }
                [void] $p.WaitForExit(15000)
                break
            }
        }
        if ($restartForNet) { $fails = 0; Start-Sleep -Seconds 2; continue }

        $up = ((Get-Date) - $started).TotalSeconds
        WLog ("FrankenPHP đã thoát (mã {0}) sau {1} giây." -f $p.ExitCode, [int] $up)
        if (Test-Path -LiteralPath $errLog) { Get-Content -LiteralPath $errLog -Tail 5 -ErrorAction SilentlyContinue | ForEach-Object { WLog "    $_" } }
        if ($up -lt 20) { $fails++ } else { $fails = 0 }
        Start-Sleep -Seconds ([Math]::Min(5 + 5 * $fails, 60))
    } catch {
        WLog ('Lỗi: ' + $_.Exception.Message)
        Start-Sleep -Seconds 15
    }
}
