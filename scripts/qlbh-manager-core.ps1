<#
    Phần xử lý (không có giao diện) của QLBH Manager. Được nạp bởi qlbh-manager-gui.ps1 và bởi các luồng nền.
    Quy ước: người nạp phải đặt trước $script:Root (thư mục QLBH), $script:LogQueue và $script:Sync.
#>
. (Join-Path $script:Root 'scripts\qlbh-caddy-lib.ps1')
$script:WebTask = 'QLBH FrankenPHP'
$script:BgTasks = @('QLBH Helper', 'QLBH Laravel Scheduler', 'QLBH Camera Stack', 'QLBH Camera Intelligence')
$script:Problems = 0

function Log([string] $Text, [string] $Color = 'Black') {
    if ($script:LogQueue) { $script:LogQueue.Enqueue([pscustomobject]@{ Time = (Get-Date); Text = $Text; Color = $Color }) }
}
function Request-Refresh { if ($script:Sync) { $script:Sync.Refresh = $true } }
function Test-Tcp([string] $HostName, [int] $Port, [int] $TimeoutMs = 300) {
    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $iar = $client.BeginConnect($HostName, $Port, $null, $null)
        if ($iar.AsyncWaitHandle.WaitOne($TimeoutMs) -and $client.Connected) { $client.EndConnect($iar); return $true }
        return $false
    } catch { return $false } finally { $client.Close() }
}
function Get-EnvValue([string] $Key) {
    $path = Join-Path $script:Root '.env'
    if (-not (Test-Path -LiteralPath $path)) { return $null }
    foreach ($line in Get-Content -LiteralPath $path) { if ($line -match ('^\s*' + [regex]::Escape($Key) + '\s*=\s*(.*)$')) { return $Matches[1].Trim().Trim('"', "'") } }
    return $null
}
function Set-EnvValue([string] $Key, [string] $Value) {
    $path = Join-Path $script:Root '.env'
    $text = [IO.File]::ReadAllText($path)
    $pattern = '(?m)^' + [regex]::Escape($Key) + '\s*=.*$'
    if ($text -match $pattern) { $text = $text -replace $pattern, ($Key + '=' + $Value.Replace('$', '$$')) }
    else { $text = $text.TrimEnd() + "`r`n$Key=$Value`r`n" }
    [IO.File]::WriteAllText($path, $text, [Text.UTF8Encoding]::new($false))
}
function Get-PortOwner([int] $Port) {
    try {
        $conn = Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction Stop | Select-Object -First 1
        return (Get-Process -Id $conn.OwningProcess -ErrorAction Stop).ProcessName
    } catch { return $null }
}
function Get-CachedIps {
    if (-not $script:ipAt -or ((Get-Date) - $script:ipAt).TotalSeconds -gt 30) {
        $script:ipCache = @(Get-QlbhLanIPv4); $script:ipAt = Get-Date
        if ($script:Sync) { $script:Sync.Ips = @($script:ipCache) }
    }
    return @($script:ipCache)
}

# ---------- ảnh chụp trạng thái (chạy ở luồng nền, giao diện chỉ đọc kết quả) ----------
function Get-StatusSnapshot {
    $rows = [ordered]@{}
    $state = Get-QlbhState
    $ips = @(Get-CachedIps)
    $urls = @()
    if (-not $state) {
        $rows['web'] = @('Firebrick', 'Chưa cấu hình FrankenPHP. Bấm "Cài / cập nhật FrankenPHP".')
        $rows['https'] = @('Gray', '-')
    } else {
        $proc = Get-Process frankenphp -ErrorAction SilentlyContinue | Select-Object -First 1
        $open = Test-Tcp '127.0.0.1' ([int] $state.port)
        if ($open -and $proc) { $rows['web'] = @('SeaGreen', "Đang chạy trên cổng $($state.port)") }
        elseif ($open) { $owner = Get-PortOwner ([int] $state.port); $rows['web'] = @('Firebrick', "Cổng $($state.port) đang bị '$owner' chiếm (không phải FrankenPHP)") }
        elseif ($proc) { $rows['web'] = @('DarkOrange', 'FrankenPHP đang chạy nhưng chưa nhận kết nối (đang khởi động hoặc lỗi cấu hình)') }
        else { $rows['web'] = @('Firebrick', 'Đã dừng') }
        if (-not $state.https) { $rows['https'] = @('Gray', 'Chưa bật. Camera trên điện thoại cần HTTPS.') }
        else {
            $httpsOpen = Test-Tcp '127.0.0.1' ([int] $state.https_port)
            $saved = @($state.https_ips)
            $changed = (@($ips | Where-Object { $saved -notcontains $_ }).Count -gt 0)
            $certReady = Test-Path -LiteralPath $script:QlbhRootCaPath
            if ($changed) { $rows['https'] = @('DarkOrange', 'IP máy đã đổi so với lúc cấu hình. Bấm "Bật / cập nhật HTTPS".') }
            elseif ($httpsOpen -and $certReady) { $rows['https'] = @('SeaGreen', "HTTPS cổng $($state.https_port) sẵn sàng") }
            elseif ($httpsOpen) { $rows['https'] = @('DarkOrange', 'HTTPS chạy nhưng chưa xuất chứng chỉ cho điện thoại') }
            else { $rows['https'] = @('Firebrick', "HTTPS cổng $($state.https_port) chưa mở (web đang dừng?)") }
        }
        $urls += "http://127.0.0.1:$($state.port)"
        foreach ($ip in $ips) { $urls += "http://${ip}:$($state.port)" }
        if ($state.https) {
            $suffix = if ([int] $state.https_port -eq 443) { '' } else { ":$($state.https_port)" }
            foreach ($ip in $ips) { $urls += "https://$ip$suffix   (camera/điện thoại)" }
        }
    }
    $svc = Get-Service -Name QLBHMySQL -ErrorAction SilentlyContinue
    $dbPort = Get-EnvValue 'DB_PORT'; if (-not $dbPort) { $dbPort = '3306' }
    if (-not $svc) { $rows['mysql'] = @('Firebrick', 'Không tìm thấy service QLBHMySQL') }
    elseif ($svc.Status -eq 'Running' -and (Test-Tcp '127.0.0.1' ([int] $dbPort))) { $rows['mysql'] = @('SeaGreen', "Đang chạy (cổng $dbPort)") }
    elseif ($svc.Status -eq 'Running') { $rows['mysql'] = @('DarkOrange', "Service chạy nhưng cổng $dbPort chưa mở") }
    else { $rows['mysql'] = @('Firebrick', "Service: $($svc.Status)") }
    $parts = @(); $missing = 0
    foreach ($name in $script:BgTasks) {
        $t = Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue
        if ($t) { $parts += ('{0}: {1}' -f ($name -replace '^QLBH ', ''), $t.State) } else { $missing++ }
    }
    if ($parts.Count) { $rows['tasks'] = @('SeaGreen', (($parts -join ' | ') + $(if ($missing) { "  (+$missing chưa cài)" } else { '' }))) }
    else { $rows['tasks'] = @('Gray', 'Chưa cài tác vụ nền (bình thường khi chạy chế độ phát triển)') }
    $overall = 'DarkOrange'
    if ($rows['web'][0] -eq 'SeaGreen' -and $rows['mysql'][0] -eq 'SeaGreen') { $overall = 'SeaGreen' }
    elseif ($rows['web'][0] -eq 'Firebrick' -or $rows['mysql'][0] -eq 'Firebrick') { $overall = 'Firebrick' }
    return [pscustomobject]@{ Stamp = [guid]::NewGuid().ToString(); Rows = $rows; Urls = ($urls -join "`r`n"); Overall = $overall; Tip = ('QLBH - Web: ' + $rows['web'][1]) }
}

# ---------- web ----------
function Stop-Web {
    if (Get-ScheduledTask -TaskName $script:WebTask -ErrorAction SilentlyContinue) { Stop-ScheduledTask -TaskName $script:WebTask -ErrorAction SilentlyContinue }
    Get-Process frankenphp -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
    Start-Sleep -Milliseconds 500
    Log 'Đã dừng FrankenPHP.' 'DarkOrange'
}
function Start-Web {
    $state = Get-QlbhState
    if (-not $state) { Log 'Chưa cấu hình FrankenPHP. Bấm "Cài / cập nhật FrankenPHP" trước.' 'Firebrick'; return $false }
    if (Get-Process frankenphp -ErrorAction SilentlyContinue) { Log 'FrankenPHP đang chạy rồi.' 'DarkOrange'; return $true }
    $owner = Get-PortOwner ([int] $state.port)
    if ($owner) { Log "Cổng $($state.port) đang bị '$owner' chiếm (Apache/nginx của Laragon?). Hãy tắt nó rồi thử lại." 'Firebrick'; return $false }
    $errLog = Join-Path $script:Root 'storage\logs\frankenphp-error.log'
    New-Item -ItemType Directory -Force -Path (Split-Path $errLog -Parent) | Out-Null
    if (Get-ScheduledTask -TaskName $script:WebTask -ErrorAction SilentlyContinue) { Start-ScheduledTask -TaskName $script:WebTask }
    else {
        Start-Process -FilePath $state.runtime -ArgumentList @('run', '--config', ('"{0}"' -f $state.caddyfile)) -WorkingDirectory (Split-Path $state.runtime -Parent) -WindowStyle Hidden -RedirectStandardError $errLog -RedirectStandardOutput (Join-Path $script:Root 'storage\logs\frankenphp-out.log')
    }
    for ($i = 0; $i -lt 20; $i++) { Start-Sleep -Milliseconds 500; if (Test-Tcp '127.0.0.1' ([int] $state.port)) { Log "FrankenPHP đã chạy (cổng $($state.port))." 'DarkGreen'; return $true } }
    Log 'FrankenPHP không mở được cổng sau 10 giây. Nhật ký lỗi:' 'Firebrick'
    if (Test-Path $errLog) { Get-Content $errLog -Tail 15 | ForEach-Object { Log "    $_" 'Firebrick' } }
    return $false
}
function Invoke-StartWeb { [void](Start-Web); Request-Refresh }
function Invoke-StopWeb { Stop-Web; Request-Refresh }
function Invoke-RestartWeb { Stop-Web; [void](Start-Web); Request-Refresh }
function Invoke-MySql([string] $Action) {
    if (-not (Test-QlbhAdmin)) { Log 'Cần quyền Administrator (mở bằng QLBH-Manager.bat).' 'Firebrick'; return }
    try {
        if ($Action -eq 'start') { Start-Service QLBHMySQL -ErrorAction Stop; Log 'Đã bật MySQL.' 'DarkGreen' }
        else { Stop-Service QLBHMySQL -Force -ErrorAction Stop; Log 'Đã dừng MySQL.' 'DarkOrange' }
    } catch { Log "Lỗi: $($_.Exception.Message)" 'Firebrick' }
    Request-Refresh
}
function Restart-BgTasks {
    foreach ($n in $script:BgTasks) {
        if (Get-ScheduledTask -TaskName $n -ErrorAction SilentlyContinue) {
            Stop-ScheduledTask -TaskName $n -ErrorAction SilentlyContinue; Start-ScheduledTask -TaskName $n -ErrorAction SilentlyContinue; Log "Đã khởi động lại: $n" 'DarkGreen'
        }
    }
    Request-Refresh
}

# ---------- HTTPS cho điện thoại / camera ----------
function Export-Cert {
    $thumb = Export-QlbhRootCa -ProjectRoot $script:Root
    if (-not $thumb) { Log 'Chưa có chứng chỉ gốc. Hãy bấm "Bật / cập nhật HTTPS" và để web chạy vài giây.' 'Firebrick'; return }
    Log "Đã xuất chứng chỉ gốc (public\certs\rootCA.crt, rootCA.cer, qlbh-lan-ca.mobileconfig). Mã: $thumb" 'DarkGreen'
    $state = Get-QlbhState; $ip = @(Get-CachedIps) | Select-Object -First 1
    if ($state -and $ip) {
        Log "Trên điện thoại (cùng Wi-Fi) mở:  http://${ip}:$($state.port)/huong-dan.html  -> tải và cài chứng chỉ, rồi vào HTTPS." 'Black'
        Log '  iPhone: Cài đặt > Đã tải về hồ sơ > Cài đặt; rồi Cài đặt chung > Giới thiệu > Cài đặt tin cậy chứng nhận > bật.' 'Gray'
        Log '  Android: Cài đặt > Bảo mật > Cài chứng chỉ > Chứng chỉ CA, chọn file rootCA.crt vừa tải.' 'Gray'
    }
}
function Enable-Https {
    $state = Get-QlbhState
    if (-not $state) { Log 'Chưa cấu hình FrankenPHP.' 'Firebrick'; return }
    Log 'Tạo lại cấu hình HTTPS theo IP hiện tại ...'
    $script:ipAt = $null
    $https = Write-QlbhCaddyfile -ProjectRoot $script:Root -Port ([int] $state.port) -Https $true -ConfigRoot (Split-Path $state.caddyfile -Parent)
    if (@($https.ips).Count -eq 0) { Log 'Không tìm thấy IP LAN. Hãy kết nối mạng rồi thử lại.' 'Firebrick'; return }
    Set-QlbhState @{ https = $true; https_port = $https.port; https_ips = @($https.ips) }
    if (Ensure-QlbhFirewall -Ports @([int] $state.port, $https.port)) { Log "Đã mở tường lửa cổng $($state.port) và $($https.port) cho mạng nội bộ." 'DarkGreen' }
    else { Log 'Chưa mở tường lửa (cần Administrator).' 'DarkOrange' }
    Stop-Web; [void](Start-Web)
    Log 'Chờ Caddy tạo chứng chỉ ...'
    for ($i = 0; $i -lt 30 -and -not (Test-Path -LiteralPath $script:QlbhRootCaPath); $i++) { Start-Sleep -Milliseconds 500 }
    Export-Cert
    Request-Refresh
}
function Trust-Local {
    if (-not (Test-QlbhAdmin)) { Log 'Cần mở bằng quyền Administrator.' 'Firebrick'; return }
    if (Install-QlbhRootCaLocal) { Log 'Máy chủ này đã tin cậy chứng chỉ. Hãy đóng và mở lại trình duyệt.' 'DarkGreen' } else { Log 'Chưa có chứng chỉ để cài. Bấm "Bật / cập nhật HTTPS" trước.' 'Firebrick' }
}
function Open-Firewall {
    $state = Get-QlbhState
    if (-not $state) { Log 'Chưa cấu hình FrankenPHP.' 'Firebrick'; return }
    $ports = @([int] $state.port); if ($state.https) { $ports += [int] $state.https_port }
    if (Ensure-QlbhFirewall -Ports $ports) { Log ('Đã mở tường lửa (chỉ mạng nội bộ) cho cổng: ' + ($ports -join ', ')) 'DarkGreen' } else { Log 'Cần mở bằng quyền Administrator.' 'Firebrick' }
}

# ---------- artisan ----------
function Invoke-ArtisanSync([string[]] $ArgList) {
    $state = Get-QlbhState
    Push-Location $script:Root
    try { $out = & $state.php_cli -c $state.php_ini artisan @ArgList 2>&1 | Out-String; return [pscustomobject]@{ Code = $LASTEXITCODE; Out = $out } } finally { Pop-Location }
}
function Invoke-ArtisanAction([string[]] $ArgList) {
    if (-not (Get-QlbhState)) { Log 'Chưa cấu hình FrankenPHP.' 'Firebrick'; return }
    $r = Invoke-ArtisanSync $ArgList
    if ($r.Out.Trim()) { Log $r.Out.TrimEnd() }
    if ($r.Code -ne 0) { Log "Lệnh artisan thất bại (mã $($r.Code))." 'Firebrick' } else { Log 'Hoàn tất.' 'DarkGreen' }
}
function Show-LastError {
    $log = Join-Path $script:Root 'storage\logs\laravel.log'
    if (-not (Test-Path -LiteralPath $log)) { Log 'Chưa có laravel.log (chưa có lỗi nào được ghi).' 'DarkGreen'; return }
    $lines = @(Get-Content -LiteralPath $log -Tail 400)
    $idx = -1
    for ($i = $lines.Count - 1; $i -ge 0; $i--) { if ($lines[$i] -match '^\[\d{4}-\d\d-\d\d.*\]\s+\S+\.(ERROR|CRITICAL|EMERGENCY|ALERT)') { $idx = $i; break } }
    if ($idx -lt 0) { Log 'Không thấy lỗi ERROR trong 400 dòng cuối của laravel.log.' 'DarkGreen'; return }
    Log 'Lỗi mới nhất trong laravel.log:' 'Firebrick'
    $text = $lines[$idx]; if ($text.Length -gt 400) { $text = $text.Substring(0, 400) + ' ...' }
    Log "    $text" 'Firebrick'
    $last = [Math]::Min($idx + 4, $lines.Count - 1)
    if ($last -gt $idx) { foreach ($t in @($lines[($idx + 1)..$last] | Where-Object { $_ -match '^#\d' })) { Log "    $t" 'Gray' } }
}

# ---------- kiểm tra và tự sửa lỗi ----------
function Ok([string] $t) { Log "  ✓ $t" 'DarkGreen' }
function Bad([string] $t) { $script:Problems++; Log "  ✗ $t" 'Firebrick' }
function Warn([string] $t) { Log "  ! $t" 'DarkOrange' }
function Fixed([string] $t) { Log "  ⚙ Đã tự sửa: $t" 'RoyalBlue' }

function Invoke-Doctor {
    $script:Problems = 0
    Log '===== KIỂM TRA & TỰ SỬA LỖI =====' 'Black'
    try {
        $state = Get-QlbhState
        if (Test-QlbhAdmin) { Ok 'Đang chạy bằng quyền Administrator' } else { Warn 'Không phải Administrator: không sửa được dịch vụ/tường lửa. Mở lại bằng QLBH-Manager.bat.' }
        if (-not $state) { Bad 'Chưa có cấu hình FrankenPHP. Bấm "Cài / cập nhật FrankenPHP".'; return }
        if (Test-Path $state.runtime) { Ok 'Có frankenphp.exe' } else { Bad "Không thấy frankenphp.exe: $($state.runtime). Bấm Cài / cập nhật FrankenPHP." }
        if (Test-Path $state.php_cli) { Ok 'Có php.exe đi kèm' } else { Bad 'Không thấy php.exe đi kèm FrankenPHP.' }
        if (-not (Test-Path (Join-Path $script:Root 'vendor\autoload.php')) -and (Test-Path $state.php_cli)) {
            Log '  … Thiếu thư mục vendor, đang tải Composer và cài thư viện PHP (cần Internet, mất vài phút) ...' 'RoyalBlue'
            try {
                $c = Install-QlbhComposerDeps -ProjectRoot $script:Root -PhpCli $state.php_cli -PhpIni $state.php_ini
                if ($c.Ok) { Fixed 'cài xong thư mục vendor (composer install --no-dev)' }
                else { ($c.Out -split "`r?`n" | Where-Object { $_.Trim() } | Select-Object -Last 6) | ForEach-Object { Log "      $_" 'Firebrick' } }
            } catch { Log "      $($_.Exception.Message)" 'Firebrick' }
        }
        if (Test-Path (Join-Path $script:Root 'vendor\autoload.php')) { Ok 'Có thư mục vendor' } else { Bad 'Thiếu vendor và không tự cài được (kiểm tra Internet rồi bấm lại "Kiểm tra & tự sửa lỗi").' }
        if (Test-Path $state.php_ini) {
            try {
                if (Ensure-QlbhCaBundle -PhpIni $state.php_ini) { Fixed 'cài chứng chỉ gốc (cacert.pem) cho PHP - sửa lỗi cURL error 60 khi gọi VietQR/HTTPS ngoài'; $script:NeedWebRestart = $true }
                else { Ok 'PHP đã có chứng chỉ gốc (cacert.pem)' }
            } catch { Warn "Không tải được cacert.pem: $($_.Exception.Message)" }
        }
        if (Test-Path (Join-Path $script:Root 'public\build\manifest.json')) { Ok 'Có giao diện đã build (public\build)' } else { Bad 'Thiếu public\build. Chạy: npm install && npm run build.' }
        $hot = Join-Path $script:Root 'public\hot'
        if (Test-Path $hot) { Remove-Item -LiteralPath $hot -Force; Fixed 'xóa public\hot (file này làm trang tải giao diện từ máy chủ Vite dev nên bị trắng)' }
        $envPath = Join-Path $script:Root '.env'
        if (-not (Test-Path $envPath) -and (Test-Path (Join-Path $script:Root '.env.example'))) {
            Copy-Item -LiteralPath (Join-Path $script:Root '.env.example') -Destination $envPath
            foreach ($kv in @(@('DB_CONNECTION','mysql'),@('DB_HOST','127.0.0.1'),@('DB_PORT','3307'),@('DB_DATABASE','qlbh'),@('DB_USERNAME','root'),@('DB_PASSWORD',''))) { Set-EnvValue $kv[0] $kv[1] }
            Fixed 'tạo .env từ .env.example (MySQL 127.0.0.1:3307, database qlbh)'
        }
        if ((Test-Path $envPath) -and -not (Get-EnvValue 'APP_KEY') -and (Test-Path (Join-Path $script:Root 'vendor\autoload.php'))) {
            $k = Invoke-ArtisanSync @('key:generate', '--force', '--no-interaction')
            if ($k.Code -eq 0) { Fixed 'tạo APP_KEY mới' } else { Bad 'Không tạo được APP_KEY.' }
        }
        if (-not (Test-Path $envPath)) { Bad 'Thiếu file .env' } else {
            if (Get-EnvValue 'APP_KEY') { Ok 'Có APP_KEY' } else { Bad 'APP_KEY trống. Chạy: php artisan key:generate' }
            if ((Get-EnvValue 'APP_DEBUG') -eq 'true') { Warn 'APP_DEBUG=true (chỉ nên dùng khi phát triển; chạy thật nên đặt false)' }
        }
        foreach ($rel in 'storage\logs', 'storage\framework\cache\data', 'storage\framework\sessions', 'storage\framework\views', 'bootstrap\cache') {
            $dir = Join-Path $script:Root $rel
            if (-not (Test-Path $dir)) { New-Item -ItemType Directory -Force -Path $dir | Out-Null; Fixed "tạo thư mục $rel" }
        }
        try { $probe = Join-Path $script:Root 'storage\logs\.probe'; [IO.File]::WriteAllText($probe, 'x'); Remove-Item $probe -Force; Ok 'Thư mục storage ghi được' } catch { Bad 'Không ghi được vào storage (kiểm tra quyền thư mục).' }
        $svc = Get-Service -Name QLBHMySQL -ErrorAction SilentlyContinue
        if (-not $svc -and (Test-QlbhAdmin) -and -not (Get-PortOwner ([int] $(if (Get-EnvValue 'DB_PORT') { Get-EnvValue 'DB_PORT' } else { 3307 })))) {
            Log '  … Chưa có MySQL, đang tải và cài MySQL 8.4 (khoảng 250 MB, mất vài phút) ...' 'RoyalBlue'
            try {
                Fixed (Install-QlbhMySql -Port ([int] $(if (Get-EnvValue 'DB_PORT') { Get-EnvValue 'DB_PORT' } else { 3307 })))
                $m = Invoke-ArtisanSync @('migrate', '--force', '--no-interaction')
                if ($m.Code -eq 0) { Fixed 'chạy migrate tạo bảng cho database mới' } else { Log ('      ' + $m.Out.Trim()) 'Firebrick' }
            } catch { Log "      $($_.Exception.Message)" 'Firebrick' }
            $svc = Get-Service -Name QLBHMySQL -ErrorAction SilentlyContinue
        }
        $dbPort = Get-EnvValue 'DB_PORT'; if (-not $dbPort) { $dbPort = '3306' }
        if (-not $svc) { Bad 'Không thấy service QLBHMySQL.' }
        else {
            if ($svc.Status -ne 'Running') {
                if (Test-QlbhAdmin) { try { Start-Service QLBHMySQL -ErrorAction Stop; Start-Sleep 3; Fixed 'khởi động service QLBHMySQL' } catch { Bad "Không bật được MySQL: $($_.Exception.Message)" } }
                else { Bad 'MySQL đang dừng (cần Administrator để bật).' }
            }
            if (Test-Tcp '127.0.0.1' ([int] $dbPort) 800) { Ok "MySQL nhận kết nối ở cổng $dbPort" } else { Bad "MySQL không mở cổng $dbPort (kiểm tra DB_PORT trong .env)." }
        }
        $ports = @([pscustomobject]@{ P = [int] $state.port; N = 'HTTP' })
        if ($state.https) { $ports += [pscustomobject]@{ P = [int] $state.https_port; N = 'HTTPS' } }
        foreach ($item in $ports) {
            $owner = Get-PortOwner $item.P
            if ($owner -and $owner -notmatch 'frankenphp') { Bad "Cổng $($item.N) $($item.P) đang bị '$owner' chiếm. Nếu là httpd/nginx của Laragon: tắt hoặc gỡ Laragon." }
        }
        if (-not (Get-Process frankenphp -ErrorAction SilentlyContinue)) { Warn 'FrankenPHP đang dừng, thử bật ...'; [void](Start-Web) }
        $code = (& curl.exe --noproxy '*' --max-time 8 -sS -o NUL -w '%{http_code}' "http://127.0.0.1:$($state.port)/login" 2>&1 | Out-String).Trim()
        if ($code -in '200', '302') { Ok "Web HTTP trả mã $code" } else { Bad "Web HTTP trả: $code" }
        if ($state.https) {
            $code = (& curl.exe --noproxy '*' -k --max-time 8 -sS -o NUL -w '%{http_code}' "https://127.0.0.1:$($state.https_port)/login" 2>&1 | Out-String).Trim()
            if ($code -in '200', '302') { Ok "Web HTTPS trả mã $code" } else { Bad "Web HTTPS trả: $code (bấm Bật / cập nhật HTTPS)" }
            $script:ipAt = $null; $now = @(Get-CachedIps); $saved = @($state.https_ips)
            if (@($now | Where-Object { $saved -notcontains $_ }).Count -gt 0) { Bad "IP máy là $($now -join ', ') nhưng chứng chỉ HTTPS cấp cho $($saved -join ', '). Bấm Bật / cập nhật HTTPS (và nên đặt IP tĩnh)." }
            else { Ok "Chứng chỉ HTTPS khớp IP: $($now -join ', ')" }
            if (Test-Path $script:QlbhRootCaPath) {
                $caThumb = [Security.Cryptography.X509Certificates.X509Certificate2]::new($script:QlbhRootCaPath).Thumbprint
                $pubFile = Join-Path $script:Root 'public\certs\rootCA.crt'; $pubThumb = $null
                if (Test-Path $pubFile) { try { $pubThumb = [Security.Cryptography.X509Certificates.X509Certificate2]::new($pubFile).Thumbprint } catch { } }
                if ($pubThumb -eq $caThumb) { Ok 'File chứng chỉ cho điện thoại khớp chứng chỉ đang dùng' }
                else { [void](Export-QlbhRootCa -ProjectRoot $script:Root); Fixed 'cập nhật public\certs\rootCA.crt - điện thoại cần tải và cài lại chứng chỉ mới' }
            } else { Warn 'Caddy chưa tạo chứng chỉ gốc.' }
        } else { Warn 'HTTPS chưa bật: camera trên điện thoại sẽ không hoạt động.' }
        foreach ($item in $ports) {
            if (Test-QlbhFirewallPort -Port $item.P) { Ok "Tường lửa đã mở cổng $($item.P)" }
            elseif (Ensure-QlbhFirewall -Ports @($item.P)) { Fixed "mở tường lửa cổng $($item.P) cho mạng nội bộ" }
            else { Warn "Tường lửa chưa mở cổng $($item.P) - điện thoại có thể không vào được (cần Administrator)." }
        }
        $ip = @(Get-CachedIps) | Select-Object -First 1
        $appUrl = Get-EnvValue 'APP_URL'
        if ($ip -and (Test-Path $envPath)) {
            $want = if ([int] $state.port -eq 80) { if ($state.https) { "https://$ip" } else { "http://$ip" } } else { "http://${ip}:$($state.port)" }
            if ($appUrl -eq $want) { Ok "APP_URL đúng ($appUrl)" }
            else {
                Warn "APP_URL=$appUrl nhưng nên là $want (camera nhận diện khuôn mặt và liên kết sao lưu dùng giá trị này)."
                $script:Sync.AppUrlProposal = @{ Old = $appUrl; New = $want }
            }
        }
        $r = Invoke-ArtisanSync @('migrate:status', '--no-interaction')
        if ($r.Code -ne 0) { Bad 'Laravel không kết nối được CSDL / chạy artisan lỗi:'; ($r.Out -split "`r?`n" | Where-Object { $_.Trim() } | Select-Object -First 4) | ForEach-Object { Log "      $_" 'Firebrick' } }
        else { $pending = @($r.Out -split "`r?`n" | Where-Object { $_ -match 'Pending' }).Count; if ($pending) { Warn "Có $pending migration chưa chạy (bấm Migrate)." } else { Ok 'CSDL kết nối được, migration đã đầy đủ' } }
        if ($script:NeedWebRestart) { $script:NeedWebRestart = $false; Stop-Web; [void](Start-Web); Log '  ⚙ Đã khởi động lại web để nhận cấu hình PHP mới.' 'RoyalBlue' }
        Show-LastError
    } catch { Bad ('Lỗi khi kiểm tra: ' + $_.Exception.Message) }
    finally {
        if ($script:Problems -eq 0) { Log '===== XONG: không có lỗi nghiêm trọng =====' 'DarkGreen' } else { Log "===== XONG: còn $($script:Problems) vấn đề cần xử lý (dòng ✗ ở trên) =====" 'Firebrick' }
        Request-Refresh
    }
}
