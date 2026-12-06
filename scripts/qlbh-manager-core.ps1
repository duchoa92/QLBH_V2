<#
    Phần xử lý (không có giao diện) của QLBH Manager. Được nạp bởi qlbh-manager-gui.ps1 và bởi các luồng nền.
    Quy ước: người nạp phải đặt trước $script:Root (thư mục QLBH), $script:LogQueue và $script:Sync.
#>
. (Join-Path $script:Root 'scripts\qlbh-caddy-lib.ps1')
. (Join-Path $script:Root 'scripts\qlbh-manager-install.ps1')
$script:WebTask = 'QLBH FrankenPHP'
$script:BgTasks = @('QLBH Helper', 'QLBH Laravel Scheduler', 'QLBH Queue Worker', 'QLBH Camera Stack', 'QLBH Camera Intelligence')
$script:Problems = 0

# Mỗi dòng nhật ký gắn với một thành phần (web, https, mysql, camera, tasks, general) để cửa sổ Nhật ký lọc theo từng dòng trạng thái.
$script:LogComp = 'general'
function Log([string] $Text, [string] $Color = 'Black', [string] $Comp = '') {
    if (-not $Comp) { $Comp = $script:LogComp }
    if ($script:LogQueue) { $script:LogQueue.Enqueue([pscustomobject]@{ Time = (Get-Date); Text = $Text; Color = $Color; Comp = $Comp }) }
}
# Trạng thái tạm thời của từng dòng (hiện ngay trên giao diện, đè lên trạng thái dò được):
#   State: checking (đang kiểm tra) | working (đang làm) | ok | warn | error. Sticky = giữ lại (vd. lỗi) cho tới khi thành phần chạy tốt trở lại.
function Set-Comp([string] $Key, [string] $State, [string] $Text, [bool] $Sticky = $false) {
    if (-not $script:Sync -or -not $script:Sync.Comp) { return }
    $prev = $script:Sync.Comp[$Key]
    $since = Get-Date; if ($prev -and $prev.State -eq $State -and -not $Sticky) { $since = $prev.Since }
    $script:Sync.Comp[$Key] = [pscustomobject]@{ State = $State; Text = $Text; Sticky = $Sticky; Since = $since; At = (Get-Date) }
}
function Clear-Comp([string] $Key) { if ($script:Sync -and $script:Sync.Comp) { $script:Sync.Comp.Remove($Key) } }
# Báo lỗi: hiện đỏ trên dòng trạng thái (giữ lại) và ghi vào nhật ký của thành phần đó.
function Fail-Comp([string] $Key, [string] $Text) { Set-Comp $Key 'error' $Text $true; Log $Text 'Firebrick' $Key }
function Format-HResult($Ex) { try { return ('0x{0:X8}' -f [int] $Ex.HResult) } catch { return '?' } }
function Request-Refresh { if ($script:Sync) { $script:Sync.ClearCache = $true; $script:Sync.Explicit = $true; $script:Sync.Refresh = $true } }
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

# ---------- bộ nhớ đệm ngắn hạn (tránh gọi artisan/đọc log mỗi 5 giây) ----------
function Get-Cached([string] $Key, [int] $Seconds, [scriptblock] $Block) {
    if (-not $script:Cache) { $script:Cache = @{} }
    $e = $script:Cache[$Key]
    if ($e -and ((Get-Date) - $e.At).TotalSeconds -lt $Seconds) { return $e.Value }
    $v = & $Block
    $script:Cache[$Key] = @{ At = (Get-Date); Value = $v }
    return $v
}
function Format-Age([datetime] $t) {
    $m = [int] ((Get-Date) - $t).TotalMinutes
    if ($m -lt 1) { return 'vừa xong' }
    if ($m -lt 60) { return "$m phút trước" }
    if ($m -lt 1440) { return ('{0} giờ trước' -f [int] ($m / 60)) }
    return ('{0} ngày trước' -f [int] ($m / 1440))
}

# ---------- chẩn đoán laravel.log: gom lỗi theo nguyên nhân, biết cách sửa ----------
# Auto = $true: nút "Kiểm tra & tự sửa lỗi" tự sửa được. Hint = cách làm tay nếu không tự sửa được.
$script:ErrorRules = @(
    @{ Id = 'ssl'; Auto = $true; Rx = 'cURL error 60|unable to get local issuer|SSL certificate problem|cURL error 77'
       Title = 'PHP không tin chứng chỉ HTTPS bên ngoài (VietQR, gọi API...)'
       Hint = 'Tự sửa: tải cacert.pem, khai báo cho PHP + web rồi khởi động lại web. Nếu vẫn lỗi: kiểm tra giờ Windows đúng chưa, tắt phần mềm diệt virus đang "quét HTTPS" hoặc proxy.' },
    @{ Id = 'db-auth'; Auto = $false; Rx = '\[1045\]|Access denied for user'
       Title = 'Sai tài khoản/mật khẩu MySQL'
       Hint = 'Mở C:\QLBH\.env, sửa DB_USERNAME và DB_PASSWORD cho khớp MySQL (mặc định root, mật khẩu trống), rồi bấm Bảo trì > Xóa cache.' },
    @{ Id = 'db-missing'; Auto = $true; Rx = '\[1049\]|Unknown database'
       Title = 'Chưa có database'
       Hint = 'Tự sửa: tạo database theo DB_DATABASE trong .env. Sau đó bấm Bảo trì > Migrate để tạo bảng.' },
    @{ Id = 'db-down'; Auto = $true; Rx = '\[2002\]|No connection could be made|actively refused'
       Title = 'Không kết nối được MySQL'
       Hint = 'Tự sửa: bật service QLBHMySQL. Nếu không được: kiểm tra DB_PORT trong .env khớp cổng MySQL (mặc định 3307).' },
    @{ Id = 'driver'; Auto = $true; Rx = 'could not find driver'
       Title = 'PHP thiếu extension pdo_mysql'
       Hint = 'Tự sửa: ghi lại php.ini của FrankenPHP rồi khởi động lại web.' },
    @{ Id = 'vite'; Auto = $true; Rx = 'Vite manifest not found|Unable to locate file in Vite manifest'
       Title = 'Chưa build giao diện (public\build)'
       Hint = 'Tự sửa: cài Node.js, npm ci, npm run build (cần Internet, vài phút).' },
    @{ Id = 'appkey'; Auto = $true; Rx = 'No application encryption key|Unsupported cipher'
       Title = 'Thiếu APP_KEY'
       Hint = 'Tự sửa: chạy php artisan key:generate.' },
    @{ Id = 'perm'; Auto = $true; Rx = 'Permission denied|failed to open stream: Permission|Access is denied'
       Title = 'Không có quyền ghi thư mục storage'
       Hint = 'Tự sửa: cấp quyền ghi cho storage và bootstrap\cache. Nếu vẫn lỗi: chạy Manager bằng Administrator.' },
    @{ Id = 'vendor'; Auto = $true; Rx = 'Class "[^"]+" not found|Failed opening required.*vendor|vendor[\\/]autoload'
       Title = 'Thiếu/hỏng thư viện PHP (vendor)'
       Hint = 'Tự sửa: composer install (cần Internet).' },
    @{ Id = 'migrate'; Auto = $false; Rx = 'Base table or view not found|Unknown column|SQLSTATE\[42S'
       Title = 'Cấu trúc database chưa cập nhật'
       Hint = 'Sao lưu trước, rồi bấm Bảo trì > Migrate.' },
    @{ Id = 'camera'; Auto = $false; Rx = '9070|mediamtx|MediaMTX|rtsp://|camera-intelligence'
       Title = 'Lỗi camera / nhận diện khuôn mặt'
       Hint = 'Xem dòng "Camera AI" ở trạng thái. Chưa cài: bấm Cài Camera AI. Đã cài mà không chạy: bật nhận diện trong QLBH > Cài đặt > Camera hoặc bấm Chạy Camera AI.' },
    @{ Id = 'timeout'; Auto = $false; Rx = 'Maximum execution time|Allowed memory size'
       Title = 'Một tác vụ chạy quá lâu hoặc hết bộ nhớ'
       Hint = 'Thường do camera/mạng chậm. Khởi động lại web (Bảo trì) và xem tác vụ nào gây ra ở laravel.log.' }
)
function Get-ErrorRule([string] $Msg) {
    foreach ($r in $script:ErrorRules) { if ($Msg -match $r.Rx) { return $r } }
    return $null
}
function Set-ErrorIgnored([string[]] $Ids) {
    $s = Get-ManagerState
    $map = @{}
    if ($s.PSObject.Properties['ignored'] -and $s.ignored) { foreach ($p in $s.ignored.PSObject.Properties) { $map[$p.Name] = $p.Value } }
    foreach ($id in $Ids) { $map[$id] = (Get-Date).ToString('o') }
    Set-ManagerState 'ignored' $map
}
# Lỗi ERROR/CRITICAL trong $Minutes phút gần nhất, đã gom nhóm. Giờ trong laravel.log là giờ của ứng dụng (UTC),
# nên tự suy ra độ lệch múi giờ bằng cách so dòng log cuối với thời điểm ghi file.
function Get-LogErrors([int] $Minutes = 60) {
    $log = Join-Path $script:Root 'storage\logs\laravel.log'
    if (-not (Test-Path -LiteralPath $log)) { return @() }
    $lines = @(Get-Content -LiteralPath $log -Tail 800 -ErrorAction SilentlyContinue)
    $rx = '^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})[^\]]*\]\s+[\w\-]+\.(\w+):\s*(.*)$'
    $inv = [Globalization.CultureInfo]::InvariantCulture
    $entries = New-Object System.Collections.ArrayList
    foreach ($ln in $lines) {
        $m = [regex]::Match([string] $ln, $rx)
        if ($m.Success) { [void] $entries.Add([pscustomobject]@{ Time = [datetime]::ParseExact($m.Groups[1].Value, 'yyyy-MM-dd HH:mm:ss', $inv); Level = $m.Groups[2].Value.ToUpper(); Msg = $m.Groups[3].Value }) }
    }
    if ($entries.Count -eq 0) { return @() }
    $offset = [TimeZoneInfo]::Local.GetUtcOffset([datetime]::Now)
    try {
        $d = (Get-Item -LiteralPath $log).LastWriteTime - $entries[$entries.Count - 1].Time
        $q = [Math]::Round($d.TotalMinutes / 15) * 15
        if ([Math]::Abs($q) -le 840) { $offset = [TimeSpan]::FromMinutes($q) }
    } catch { }
    $ign = $null; $st = Get-ManagerState
    if ($st.PSObject.Properties['ignored']) { $ign = $st.ignored }
    $now = Get-Date
    $groups = @{}
    foreach ($e in $entries) {
        if ($e.Level -notin 'ERROR', 'CRITICAL', 'EMERGENCY', 'ALERT') { continue }
        $t = $e.Time + $offset
        $age = ($now - $t).TotalMinutes
        if ($age -gt $Minutes -or $age -lt -10) { continue }
        $rule = Get-ErrorRule $e.Msg
        if ($rule) { $id = $rule.Id } else { $clean = ($e.Msg -replace '\d+', '#'); if ($clean.Length -gt 50) { $clean = $clean.Substring(0, 50) }; $id = 'other-' + $clean }
        if ($ign -and $ign.PSObject.Properties[$id]) {
            $ts = [datetime]::Parse([string] $ign.PSObject.Properties[$id].Value, $inv, [Globalization.DateTimeStyles]::RoundtripKind)
            if ($t -le $ts) { continue }
        }
        $sample = $e.Msg; if ($sample.Length -gt 220) { $sample = $sample.Substring(0, 220) + ' ...' }
        if (-not $groups.ContainsKey($id)) { $groups[$id] = [pscustomobject]@{ Id = $id; Rule = $rule; Count = 0; Last = $t; Sample = $sample } }
        $g = $groups[$id]; $g.Count++; if ($t -gt $g.Last) { $g.Last = $t; $g.Sample = $sample }
    }
    return @($groups.Values | Sort-Object Last -Descending)
}

# ---------- ảnh chụp trạng thái (chạy ở luồng nền, giao diện chỉ đọc kết quả) ----------
# Ui.* cho biết mỗi nút điều khiển đang ở trạng thái nào (nhãn nút đổi theo đó). Next = việc nên làm tiếp theo.
function Get-StatusSnapshot {
    if ($script:Sync -and $script:Sync.ClearCache) { $script:Sync.ClearCache = $false; $script:Cache = @{} }
    $rows = [ordered]@{}
    $ui = @{ HasState = $false; Web = 'install'; MySql = 'install'; Https = 'enable'; Camera = 'install'; Log = 'open'; ErrCount = 0; WebOpen = $false; Admin = (Test-QlbhAdmin); LegacyCamera = $false }
    $state = Get-QlbhState
    $ips = @(Get-CachedIps)
    $urls = @()
    $httpsChanged = $false; $certReady = $false; $httpsOpen = $false
    if (-not $state) {
        $rows['web'] = @('Firebrick', 'Chưa cài web server (FrankenPHP). Bấm "Cài web".')
        $rows['https'] = @('Gray', '-')
    } else {
        $ui.HasState = $true
        $proc = Get-Process frankenphp -ErrorAction SilentlyContinue | Select-Object -First 1
        $open = Test-Tcp '127.0.0.1' ([int] $state.port)
        if ($open -and $proc) { $rows['web'] = @('SeaGreen', "Đang chạy trên cổng $($state.port)"); $ui.Web = 'stop'; $ui.WebOpen = $true }
        elseif ($open) { $owner = Get-PortOwner ([int] $state.port); $rows['web'] = @('Firebrick', "Cổng $($state.port) đang bị '$owner' chiếm (không phải FrankenPHP)"); $ui.Web = 'conflict' }
        elseif ($proc) { $rows['web'] = @('DarkOrange', 'FrankenPHP đang chạy nhưng chưa nhận kết nối (đang khởi động hoặc lỗi cấu hình)'); $ui.Web = 'stop' }
        else { $rows['web'] = @('Firebrick', 'Đã dừng'); $ui.Web = 'start' }
        if (-not (Test-Path -LiteralPath $state.php_cli)) {
            $ui.PhpMissing = $true
            if ($ui.Web -ne 'stop') { $rows['web'] = @('Firebrick', 'Thiếu php.exe trong runtime FrankenPHP. Bấm "Cài web" để tải lại.'); $ui.Web = 'install' }
        }
        if (-not $state.https) { $rows['https'] = @('Gray', 'Chưa bật. Camera trên điện thoại cần HTTPS.'); $ui.Https = 'enable' }
        else {
            $httpsOpen = Test-Tcp '127.0.0.1' ([int] $state.https_port)
            $saved = @($state.https_ips)
            $httpsChanged = (@($ips | Where-Object { $saved -notcontains $_ }).Count -gt 0)
            $certReady = Test-Path -LiteralPath $script:QlbhRootCaPath
            if ($httpsChanged) { $rows['https'] = @('DarkOrange', 'IP máy đã đổi so với lúc cấu hình. Bấm "Cập nhật HTTPS".'); $ui.Https = 'update' }
            elseif ($httpsOpen -and $certReady) {
                $pub = Test-Path -LiteralPath (Join-Path $script:Root 'public\certs\rootCA.crt')
                if ($pub) { $rows['https'] = @('SeaGreen', "HTTPS cổng $($state.https_port) sẵn sàng"); $ui.Https = 'share' }
                else { $rows['https'] = @('DarkOrange', 'HTTPS chạy nhưng chưa xuất chứng chỉ cho điện thoại'); $ui.Https = 'export' }
            }
            elseif ($httpsOpen) { $rows['https'] = @('DarkOrange', 'HTTPS chạy nhưng chưa xuất chứng chỉ cho điện thoại'); $ui.Https = 'export' }
            else { $rows['https'] = @('Firebrick', "HTTPS cổng $($state.https_port) chưa mở (web đang dừng?)"); $ui.Https = 'update' }
        }
        $urls += "http://127.0.0.1:$($state.port)"
        foreach ($ip in $ips) { $urls += "http://${ip}:$($state.port)" }
        if ($state.https) {
            $suffix = if ([int] $state.https_port -eq 443) { '' } else { ":$($state.https_port)" }
            foreach ($ip in $ips) { $urls += "https://$ip$suffix   (camera/điện thoại)" }
        }
    }
    # Truy cập từ xa (Tailscale Funnel)
    $ui.Remote = 'enable'
    $ri = Get-Cached 'remote' 20 { Get-RemoteInfo }
    switch ($ri.State) {
        'none' { $rows['remote'] = @('Gray', 'Chưa bật (Tailscale Funnel). Bấm "Bật truy cập từ xa" để dùng ngoài cửa hàng.'); $ui.Remote = 'enable' }
        'login' { $rows['remote'] = @('DarkOrange', 'Tailscale chưa đăng nhập. Bấm "Bật truy cập từ xa" rồi đăng nhập trong trình duyệt.'); $ui.Remote = 'enable' }
        'off' { $rows['remote'] = @('Gray', 'Đã có Tailscale nhưng Funnel đang tắt.'); $ui.Remote = 'enable' }
        'on' { $rows['remote'] = @('SeaGreen', "Đang bật: $($ri.Url)"); $ui.Remote = 'disable'; $urls += "$($ri.Url)   (truy cập từ xa)" }
    }
    # MySQL
    $svc = Get-Service -Name QLBHMySQL -ErrorAction SilentlyContinue
    $dbPort = Get-EnvValue 'DB_PORT'; if (-not $dbPort) { $dbPort = '3306' }
    if (-not $svc) { $rows['mysql'] = @('Firebrick', 'Chưa cài MySQL (service QLBHMySQL). Bấm "Cài MySQL".'); $ui.MySql = 'install' }
    elseif ($svc.Status -eq 'Running' -and (Test-Tcp '127.0.0.1' ([int] $dbPort))) { $rows['mysql'] = @('SeaGreen', "Đang chạy (cổng $dbPort)"); $ui.MySql = 'stop' }
    elseif ($svc.Status -eq 'Running') { $rows['mysql'] = @('DarkOrange', "Service chạy nhưng cổng $dbPort chưa mở"); $ui.MySql = 'stop' }
    else { $rows['mysql'] = @('Firebrick', "Đã dừng (service: $($svc.Status))"); $ui.MySql = 'start' }
    # Tác vụ nền
    $viState = @{ Ready = 'sẵn sàng'; Running = 'đang chạy'; Disabled = 'tắt'; Queued = 'chờ'; Unknown = '?' }
    $viName = @{ 'Helper' = 'Helper'; 'Laravel Scheduler' = 'Lịch nền'; 'Queue Worker' = 'Queue'; 'Camera Stack' = 'Camera Stack (cũ)'; 'Camera Intelligence' = 'Camera AI' }
    $parts = @(); $missing = 0; $taskStates = @{}
    foreach ($name in $script:BgTasks) {
        $t = Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue
        if ($t) {
            $taskStates[$name] = [string] $t.State
            $short = $name -replace '^QLBH ', ''
            $label = $short; if ($viName.ContainsKey($short)) { $label = $viName[$short] }
            $stText = [string] $t.State; if ($viState.ContainsKey($stText)) { $stText = $viState[$stText] }
            $parts += ('{0}: {1}' -f $label, $stText)
            if ($short -eq 'Camera Stack') { $ui.LegacyCamera = $true }
        } else { $missing++ }
    }
    if ($parts.Count) { $rows['tasks'] = @('SeaGreen', (($parts -join ' | ') + $(if ($missing) { "  (+$missing chưa cài)" } else { '' }))) }
    else { $rows['tasks'] = @('Gray', 'Chưa cài tác vụ nền (bình thường khi chạy chế độ phát triển)') }
    # Camera AI
    $cam = Get-CameraInfo
    $desired = Get-Cached 'camdesired' 45 { Get-CameraDesired }
    if (-not $cam.HasFolder) { $rows['camera'] = @('Gray', 'Không có thư mục camera-intelligence'); $ui.Camera = 'none' }
    elseif (-not $cam.Complete) {
        $rows['camera'] = @('Gray', ('Chưa cài đủ: thiếu ' + ($cam.Missing -join ', ') + '. Chỉ cần khi dùng nhận diện khuôn mặt.')); $ui.Camera = 'install'
    }
    elseif ($cam.WorkerUp) { $rows['camera'] = @('SeaGreen', 'Đang chạy (cổng 9070)'); $ui.Camera = 'stop' }
    elseif ($desired -eq $false) { $rows['camera'] = @('Gray', 'Đã cài, đang TẮT theo Cài đặt QLBH (bình thường nếu chưa dùng nhận diện)'); $ui.Camera = 'settings' }
    elseif ($desired -eq $true) { $rows['camera'] = @('DarkOrange', 'Cài đặt yêu cầu chạy nhưng dịch vụ chưa chạy. Bấm "Chạy Camera AI".'); $ui.Camera = 'start' }
    else { $rows['camera'] = @('Gray', 'Đã cài, đang dừng'); $ui.Camera = 'start' }
    # Lỗi mới trong laravel.log
    $errs = @(Get-Cached 'logerr' 15 { Get-LogErrors 60 })
    $ui.ErrCount = $errs.Count
    if ($errs.Count -gt 0) { $ui.Log = 'view' }
    # Việc nên làm tiếp theo
    $hasVendor = Test-Path -LiteralPath (Join-Path $script:Root 'vendor\autoload.php')
    $hasBuild = Test-Path -LiteralPath (Join-Path $script:Root 'public\build\manifest.json')
    $hasEnv = Test-Path -LiteralPath (Join-Path $script:Root '.env')
    $next = $null
    if (-not $state) {
        $next = @{ Level = 'todo'; Action = 'install-web'; Title = 'Bước 1: cài web server (FrankenPHP)'
            Steps = "1. Máy phải có Internet (hoặc có sẵn thư mục offline đi kèm bộ cài); mở Manager bằng QLBH-Manager.bat (quyền Administrator).`r`n2. Bấm [Làm ngay]: tự tải FrankenPHP + PHP, chứng chỉ SSL và thư viện PHP (vài phút).`r`n3. Xong, bấm [Kiểm tra & tự sửa lỗi]: tự cài MySQL, giao diện, Visual C++ nếu thiếu." }
    }
    elseif (-not $ui.Admin) {
        $next = @{ Level = 'todo'; Action = 'none'; Title = 'Đang chạy quyền thường - nhiều nút sẽ không dùng được'
            Steps = "Đóng cửa sổ này (chuột phải biểu tượng khay > Thoát), rồi bấm đúp QLBH-Manager.bat và chọn Yes ở hộp thoại Administrator." }
    }
    elseif ($ui.PhpMissing) {
        $next = @{ Level = 'todo'; Action = 'install-web'; Title = 'Runtime FrankenPHP thiếu php.exe'
            Steps = "Bấm [Làm ngay] để tải lại FrankenPHP + PHP (cần Internet, khoảng 100 MB).`r`nCác nút cài thư viện PHP / chạy lệnh Laravel chỉ dùng được sau khi có php.exe." }
    }
    elseif (-not $hasEnv -or -not $hasVendor -or -not $hasBuild -or -not $svc) {
        $need = @(); if (-not $hasEnv) { $need += 'file .env' }; if (-not $hasVendor) { $need += 'thư viện PHP (vendor)' }; if (-not $hasBuild) { $need += 'giao diện (public\build)' }; if (-not $svc) { $need += 'MySQL' }
        $next = @{ Level = 'todo'; Action = 'doctor'; Title = 'Còn thiếu: ' + ($need -join ', ')
            Steps = "Bấm [Làm ngay] (Kiểm tra & tự sửa lỗi): tự tải và cài phần thiếu, cần Internet, có thể mất 5-10 phút.`r`nNếu báo lỗi đỏ: đọc dòng → ngay dưới nó, làm theo rồi bấm lại." }
    }
    elseif ($ui.Web -eq 'conflict') {
        $next = @{ Level = 'todo'; Action = 'release-port'; Title = 'Cổng web đang bị chương trình khác chiếm'
            Steps = "Thường là Apache/nginx của Laragon hoặc IIS.`r`nBấm [Làm ngay] để tắt chương trình đó, rồi bấm Chạy web.`r`nHoặc đổi 'Cổng HTTP' (vd. 8080) ở dòng Cài đặt và bấm Áp dụng." }
    }
    elseif ($ui.Web -ne 'stop') {
        $next = @{ Level = 'todo'; Action = 'start-web'; Title = 'Web đang dừng'; Steps = 'Bấm [Làm ngay] để chạy web. Nếu không lên, bấm Kiểm tra & tự sửa lỗi để xem nguyên nhân.' }
    }
    elseif ($ui.MySql -eq 'start') {
        $next = @{ Level = 'todo'; Action = 'start-mysql'; Title = 'MySQL đang dừng - cửa hàng chưa bán hàng được'; Steps = 'Bấm [Làm ngay] để bật MySQL.' }
    }
    elseif ($ui.Https -eq 'enable') {
        $next = @{ Level = 'todo'; Action = 'enable-https'; Title = 'Bật HTTPS để điện thoại dùng được camera/quét mã'
            Steps = "1. Bấm [Làm ngay]: tạo chứng chỉ theo IP máy, mở tường lửa, xuất chứng chỉ.`r`n2. Trên điện thoại (cùng Wi-Fi): bấm 'Chép link điện thoại', mở link, cài chứng chỉ theo hướng dẫn.`r`n3. Vào https://<IP máy> trên điện thoại." }
    }
    elseif ($ui.Https -eq 'update') {
        $next = @{ Level = 'todo'; Action = 'enable-https'; Title = 'HTTPS cần cập nhật (IP máy đổi hoặc cổng chưa mở)'
            Steps = "Bấm [Làm ngay] để cấp lại chứng chỉ theo IP hiện tại.`r`nNên đặt IP tĩnh cho máy chủ trong QLBH > Cài đặt > Mạng & máy chủ để IP không đổi nữa." }
    }
    elseif ($ui.Https -eq 'export') {
        $next = @{ Level = 'todo'; Action = 'export-cert'; Title = 'Chưa xuất chứng chỉ cho điện thoại'; Steps = 'Bấm [Làm ngay] để xuất chứng chỉ, sau đó chép link cho điện thoại.' }
    }
    elseif ($ui.ErrCount -gt 0) {
        $next = @{ Level = 'todo'; Action = 'doctor'; Title = "Có $($ui.ErrCount) nhóm lỗi mới trong laravel.log (60 phút qua)"
            Steps = "Bấm [Làm ngay] (Kiểm tra & tự sửa lỗi): tự sửa lỗi có thể sửa, còn lại sẽ có hướng dẫn làm tay.`r`nChỉ muốn đọc lỗi: bấm nút 'Xem lỗi mới nhất'." }
    }
    else {
        $next = @{ Level = 'ok'; Action = 'none'; Title = 'Mọi thứ đã sẵn sàng'
            Steps = "Mở trang web để dùng. Điện thoại: bấm 'Chép link điện thoại' nếu cần cài chứng chỉ cho máy mới.`r`nGặp sự cố: bấm [Kiểm tra & tự sửa lỗi]." }
    }
    $info = @{ Port = 0; HttpsPort = 0; Https = $false; Ip = ''; RemoteState = [string] $ri.State; RemoteUrl = [string] $ri.Url; Tasks = $taskStates }
    if ($state) { $info.Port = [int] $state.port; $info.HttpsPort = [int] $state.https_port; $info.Https = [bool] $state.https }
    $info.Ip = [string] (@($ips) | Select-Object -First 1)
    $overall = 'DarkOrange'
    if ($rows['web'][0] -eq 'SeaGreen' -and $rows['mysql'][0] -eq 'SeaGreen') { $overall = 'SeaGreen' }
    elseif ($rows['web'][0] -eq 'Firebrick' -or $rows['mysql'][0] -eq 'Firebrick') { $overall = 'Firebrick' }
    return [pscustomobject]@{ Stamp = [guid]::NewGuid().ToString(); Rows = $rows; Urls = ($urls -join "`r`n"); Overall = $overall; Tip = ('QLBH - Web: ' + $rows['web'][1]); Ui = $ui; Next = $next; Info = $info }
}

# ---------- Truy cập từ xa (Tailscale Funnel): điện thoại / máy ngoài cửa hàng vào được qua https://ten-may.ten-tailnet.ts.net ----------
function Get-TailscaleExe {
    foreach ($p in @((Join-Path ([string] $env:ProgramFiles) 'Tailscale\tailscale.exe'), 'C:\Program Files (x86)\Tailscale\tailscale.exe')) { if (Test-Path -LiteralPath $p) { return $p } }
    return $null
}
# Chạy tailscale.exe có giới hạn thời gian (tránh treo Manager). Trả về @{ Code; Out }.
function Invoke-Tailscale([string[]] $ArgList, [int] $TimeoutSec = 6) {
    $exe = Get-TailscaleExe
    if (-not $exe) { return @{ Code = -1; Out = 'Chưa cài Tailscale' } }
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $exe; $psi.Arguments = (($ArgList | ForEach-Object { if ($_ -match '\s') { '"' + $_ + '"' } else { $_ } }) -join ' ')
    $psi.UseShellExecute = $false; $psi.RedirectStandardOutput = $true; $psi.RedirectStandardError = $true; $psi.CreateNoWindow = $true
    $proc = [System.Diagnostics.Process]::Start($psi)
    $so = $proc.StandardOutput.ReadToEndAsync(); $se = $proc.StandardError.ReadToEndAsync()
    if (-not $proc.WaitForExit($TimeoutSec * 1000)) { try { $proc.Kill() } catch { }; return @{ Code = -2; Out = ($so.Result + ' ' + $se.Result).Trim() } }
    return @{ Code = $proc.ExitCode; Out = ($so.Result + "`n" + $se.Result).Trim() }
}
# State: none (chưa cài Tailscale) | login (chưa đăng nhập) | off (đã đăng nhập, Funnel chưa bật) | on (Funnel đang bật) ; Url = địa chỉ https công khai
function Get-RemoteInfo {
    $r = [pscustomobject]@{ State = 'none'; Url = $null; Detail = ''; AuthUrl = $null }
    if (-not (Get-TailscaleExe)) { return $r }
    $st = Invoke-Tailscale @('status', '--json') 6
    $backend = ''; $dns = ''; $auth = ''
    try { $j = $st.Out | ConvertFrom-Json; $backend = [string] $j.BackendState; $dns = ([string] $j.Self.DNSName).TrimEnd('.'); $auth = [string] $j.AuthURL } catch { }
    if ($auth) { $r.AuthUrl = $auth }
    if ($backend -ne 'Running') { $r.State = 'login'; $r.Detail = $backend; return $r }
    # Chỉ coi là "bật" khi Funnel thật sự công khai ra Internet. Mới có Serve (chỉ trong mạng Tailscale) thì chưa phải.
    $fn = Invoke-Tailscale @('funnel', 'status') 5
    $text = [string] $fn.Out
    $m = [regex]::Match($text, 'https://[a-zA-Z0-9.-]+\.ts\.net')
    if ($fn.Code -eq 0 -and $m.Success -and $text -match '(?i)funnel on') { $r.State = 'on'; $r.Url = $m.Value; return $r }
    $fj = Invoke-Tailscale @('funnel', 'status', '--json') 5
    try {
        $cfg = $fj.Out | ConvertFrom-Json
        if ($cfg.AllowFunnel) {
            foreach ($prop in $cfg.AllowFunnel.PSObject.Properties) {
                if ($prop.Value -eq $true) { $r.State = 'on'; $r.Url = 'https://' + ([string] $prop.Name -replace ':\d+$', ''); return $r }
            }
        }
    } catch { }
    $r.State = 'off'; if ($dns) { $r.Url = "https://$dns" }
    return $r
}
function Enable-RemoteAccess {
    $script:LogComp = 'remote'
    if (-not (Test-QlbhAdmin)) { Fail-Comp 'remote' 'Không thể thực hiện: cần quyền Administrator (mở bằng QLBH-Manager.bat).'; return }
    $state = Get-QlbhState
    if (-not $state) { Fail-Comp 'remote' 'Chưa cài web. Bấm "Cài web" trước.'; return }
    if ((Get-EnvValue 'APP_DEBUG') -match '^(1|true|yes|on)$' -or (Get-EnvValue 'APP_ENV') -ne 'production') {
        Fail-Comp 'remote' 'Chỉ bật truy cập từ xa ở chế độ chạy thật. Bấm Áp dụng ở dòng Cài đặt web (cài lại ở chế độ chạy thật), rồi thử lại.'; return
    }
    $port = 0; try { $port = [int] $state.port } catch { }
    if ($port -le 0) { $port = 80 }
    $target = "http://127.0.0.1:$port"      # nói rõ đích (không chỉ số cổng) để Tailscale không đoán sai giao thức
    if (-not (Test-Tcp '127.0.0.1' $port)) { Fail-Comp 'remote' "Web chưa chạy ở cổng $port. Bấm Chạy web trước rồi bật lại truy cập từ xa."; return }

    $ts = Get-TailscaleExe
    if (-not $ts) {
        if (-not (Test-Internet)) { Fail-Comp 'remote' 'Cần Internet để tải Tailscale.'; return }
        $winget = Get-Command winget.exe -ErrorAction SilentlyContinue
        if (-not $winget) { Fail-Comp 'remote' 'Máy không có winget. Tải Tailscale tại https://tailscale.com/download rồi bấm lại.'; return }
        Set-Comp 'remote' 'working' 'Đang cài Tailscale (winget) ...'
        [void](Invoke-NativeLogged $winget.Source @('install', '--id', 'Tailscale.Tailscale', '-e', '--silent', '--accept-package-agreements', '--accept-source-agreements'))
        $ts = Get-TailscaleExe
        if (-not $ts) { Fail-Comp 'remote' 'Cài Tailscale xong nhưng không tìm thấy tailscale.exe.'; return }
        Log '  ⚙ Đã cài Tailscale.' 'RoyalBlue'
    }
    # Dịch vụ Tailscale phải chạy; vừa cài xong có thể cần vài giây mới sẵn sàng.
    $svc = Get-Service -Name 'Tailscale' -ErrorAction SilentlyContinue
    if ($svc -and $svc.Status -ne 'Running') {
        try { Start-Service -Name 'Tailscale' -ErrorAction Stop } catch { Log ('  Không khởi động được dịch vụ Tailscale: ' + $_.Exception.Message) 'DarkOrange' }
    }
    for ($i = 0; $i -lt 10; $i++) { if ((Invoke-Tailscale @('status', '--json') 4).Out -match 'BackendState') { break }; Start-Sleep -Seconds 2 }

    $info = Get-RemoteInfo
    if ($info.State -eq 'login') {
        Set-Comp 'remote' 'working' 'Đang chờ đăng nhập Tailscale (trình duyệt sẽ mở) ...'
        $up = Invoke-Tailscale @('up', '--unattended', '--timeout=15s') 25
        $login = [regex]::Match([string] $up.Out, 'https://login\.tailscale\.com/\S+')
        $loginUrl = if ($login.Success) { $login.Value } else { [string] (Get-RemoteInfo).AuthUrl }
        if ($loginUrl) { Log "Đăng nhập Tailscale tại: $loginUrl" 'Black'; try { Start-Process $loginUrl } catch { } }
        else { Log ('  tailscale up: ' + [string] $up.Out) 'DarkOrange' }
        $deadline = (Get-Date).AddMinutes(4)
        while ((Get-Date) -lt $deadline) { Start-Sleep -Seconds 3; if ((Get-RemoteInfo).State -ne 'login') { break } }
        if ((Get-RemoteInfo).State -eq 'login') { Fail-Comp 'remote' 'Chưa đăng nhập Tailscale (hết 4 phút). Đăng nhập trong trình duyệt vừa mở rồi bấm lại.'; return }
        Log '  ✓ Đã đăng nhập Tailscale.' 'DarkGreen'
    }

    Set-Comp 'remote' 'working' 'Đang bật Funnel ...'
    $opened = $false; $fn = $null; $deadline = (Get-Date).AddMinutes(4)
    while ($true) {
        $fn = Invoke-Tailscale @('funnel', '--bg', $target) 25
        $approve = [regex]::Match([string] $fn.Out, 'https://login\.tailscale\.com/\S+')
        # Lệnh thành công cũng in địa chỉ công khai; chỉ coi là "cần duyệt" khi có liên kết duyệt và chưa thấy "Available on the internet".
        if (-not $approve.Success -or ([string] $fn.Out) -match 'Available on the internet') { break }
        if (-not $opened) {
            Log "Tailscale cần bạn bật/duyệt Funnel (một lần): $($approve.Value)" 'DarkOrange'; try { Start-Process $approve.Value } catch { }
            $opened = $true; Set-Comp 'remote' 'working' 'Đang chờ bạn duyệt Funnel trong trình duyệt ...'
        }
        if ((Get-Date) -gt $deadline) { Fail-Comp 'remote' 'Chưa duyệt Funnel (hết 4 phút). Duyệt trong trang Tailscale vừa mở rồi bấm lại.'; return }
        Start-Sleep -Seconds 5
    }
    $now = $null
    for ($i = 0; $i -lt 6; $i++) { $now = Get-RemoteInfo; if ($now.State -eq 'on') { break }; Start-Sleep -Seconds 2 }
    if ($now.State -eq 'on') { Log "  ✓ Truy cập từ xa đã bật: $($now.Url)" 'DarkGreen'; Clear-Comp 'remote' }
    else { Fail-Comp 'remote' ('Không bật được Funnel. Kiểm tra quyền Funnel, MagicDNS và HTTPS trong Tailscale Admin Console (login.tailscale.com/admin). ' + (([string] $fn.Out -split "`r?`n" | Where-Object { $_.Trim() } | Select-Object -Last 1))) }
    Request-Refresh
}
function Disable-RemoteAccess {
    $script:LogComp = 'remote'
    $r = Invoke-Tailscale @('funnel', 'reset') 15
    if ($r.Code -ne 0) { $r = Invoke-Tailscale @('serve', 'reset') 15 }
    if ($r.Code -eq 0) { Log '  ✓ Đã tắt truy cập từ xa (Funnel).' 'DarkGreen'; Clear-Comp 'remote' } else { Fail-Comp 'remote' ('Không tắt được Funnel: ' + $r.Out) }
    Request-Refresh
}

# ---------- web ----------
function Stop-Web {
    $prevComp = $script:LogComp; $script:LogComp = 'web'
    try {
        Set-Comp 'web' 'working' 'Đang dừng web ...'
        if (Get-ScheduledTask -TaskName $script:WebTask -ErrorAction SilentlyContinue) { Stop-ScheduledTask -TaskName $script:WebTask -ErrorAction SilentlyContinue }
        Get-Process frankenphp -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
        for ($i = 0; $i -lt 10 -and (Get-Process frankenphp -ErrorAction SilentlyContinue); $i++) { Start-Sleep -Milliseconds 500 }
        if (Get-Process frankenphp -ErrorAction SilentlyContinue) { Fail-Comp 'web' 'Không thể dừng web: tiến trình frankenphp vẫn còn chạy (thử chạy bằng quyền Administrator).' }
        else { Log 'Đã dừng FrankenPHP.' 'DarkOrange'; Clear-Comp 'web' }
    } finally { $script:LogComp = $prevComp }
}
function Start-Web {
    $prevComp = $script:LogComp; $script:LogComp = 'web'
    try {
        $state = Get-QlbhState
        if (-not $state) { Fail-Comp 'web' 'Không thể chạy web: chưa cấu hình FrankenPHP. Bấm "Cài web" trước.'; return $false }
        if (Get-Process frankenphp -ErrorAction SilentlyContinue) { Log 'FrankenPHP đang chạy rồi.' 'DarkOrange'; Clear-Comp 'web'; return $true }
        Set-Comp 'web' 'working' 'Đang mở web: kiểm tra cổng ...'
        $owner = Get-PortOwner ([int] $state.port)
        if ($owner) { Fail-Comp 'web' "Không thể chạy web: cổng $($state.port) đang bị '$owner' chiếm (Apache/nginx của Laragon?). Hãy tắt nó rồi thử lại."; return $false }
        if (-not (Test-Path -LiteralPath $state.runtime)) { Fail-Comp 'web' "Không thể chạy web: thiếu $($state.runtime). Bấm 'Cài web' để tải lại."; return $false }
        $errLog = Join-Path $script:Root 'storage\logs\frankenphp-error.log'
        New-Item -ItemType Directory -Force -Path (Split-Path $errLog -Parent) | Out-Null
        # Buộc FrankenPHP dùng đúng php.ini của QLBH (extension + chứng chỉ SSL), không phụ thuộc thư mục làm việc.
        if ($state.php_ini) { $env:PHPRC = (Split-Path $state.php_ini -Parent) }
        $proc = $null; $viaTask = $false
        Set-Comp 'web' 'working' 'Đang mở web: khởi động FrankenPHP ...'
        # Luôn chạy qua tác vụ nền (script run-qlbh-web.ps1 tự theo dõi đổi mạng). Thiếu tác vụ thì tạo lại.
        if (-not (Get-ScheduledTask -TaskName $script:WebTask -ErrorAction SilentlyContinue) -and (Test-QlbhAdmin)) {
            try { Register-QlbhWebTask -ProjectRoot $script:Root -TaskName $script:WebTask; Log 'Đã tạo lại tác vụ tự chạy web cùng Windows.' 'DarkGreen' }
            catch { Log ('Không tạo được tác vụ tự chạy web: ' + $_.Exception.Message) 'Firebrick' }
        }
        if (Get-ScheduledTask -TaskName $script:WebTask -ErrorAction SilentlyContinue) { $viaTask = $true; Start-ScheduledTask -TaskName $script:WebTask }
        else {
            try { $proc = Start-Process -FilePath $state.runtime -ArgumentList @('run', '--config', ('"{0}"' -f $state.caddyfile)) -WorkingDirectory (Split-Path $state.runtime -Parent) -WindowStyle Hidden -RedirectStandardError $errLog -RedirectStandardOutput (Join-Path $script:Root 'storage\logs\frankenphp-out.log') -PassThru }
            catch { Fail-Comp 'web' ("Không thể chạy web: Windows không mở được frankenphp.exe (mã " + (Format-HResult $_.Exception) + '): ' + $_.Exception.Message + ' - có thể phần mềm diệt virus đã chặn/xóa file.'); return $false }
        }
        for ($i = 1; $i -le 40; $i++) {
            Start-Sleep -Milliseconds 500
            if (Test-Tcp '127.0.0.1' ([int] $state.port)) { Log "FrankenPHP đã chạy (cổng $($state.port))." 'DarkGreen'; Clear-Comp 'web'; return $true }
            if ($proc -and $proc.HasExited) { break }
            Set-Comp 'web' 'working' ('Đang mở web: chờ cổng {0} mở ({1}/20 giây) ...' -f $state.port, [int]($i / 2))
        }
        $svcLog = Join-Path $script:Root 'storage\logs\web-service.log'
        $code = ''
        if ($proc -and $proc.HasExited) { $code = "tiến trình thoát với mã $($proc.ExitCode)" }
        elseif ($viaTask) { try { $code = 'mã tác vụ 0x{0:X}' -f [int] (Get-ScheduledTaskInfo -TaskName $script:WebTask).LastTaskResult } catch { } }
        else { $code = 'không thoát nhưng không nhận kết nối' }
        Fail-Comp 'web' ("Không thể chạy web: cổng $($state.port) không mở" + $(if ($code) { " ($code)" } else { '' }) + '. Bấm vào dòng này để xem nhật ký lỗi.')
        Log 'Nhật ký lỗi FrankenPHP:' 'Firebrick'
        if (Test-Path $svcLog) { Get-Content $svcLog -Tail 8 | ForEach-Object { Log "    $_" 'Firebrick' } }
        if (Test-Path $errLog) { Get-Content $errLog -Tail 15 | ForEach-Object { Log "    $_" 'Firebrick' } }
        return $false
    } finally { $script:LogComp = $prevComp }
}
function Invoke-StartWeb { [void](Start-Web); Request-Refresh }
function Invoke-StopWeb { Stop-Web; Request-Refresh }
function Invoke-RestartWeb { Stop-Web; [void](Start-Web); Request-Refresh }
function Invoke-MySql([string] $Action) {
    $script:LogComp = 'mysql'
    if (-not (Test-QlbhAdmin)) { Fail-Comp 'mysql' 'Không thể thực hiện: cần quyền Administrator (mở bằng QLBH-Manager.bat).'; return }
    try {
        if ($Action -eq 'start') {
            Set-Comp 'mysql' 'working' 'Đang bật MySQL ...'
            try {
                Start-Service QLBHMySQL -ErrorAction Stop
                $dbPort = Get-EnvValue 'DB_PORT'; if (-not $dbPort) { $dbPort = '3306' }
                for ($i = 1; $i -le 20 -and -not (Test-Tcp '127.0.0.1' ([int] $dbPort)); $i++) { Set-Comp 'mysql' 'working' ("Đang bật MySQL: chờ cổng $dbPort mở ($([int]($i / 2))/10 giây) ..."); Start-Sleep -Milliseconds 500 }
                if (Test-Tcp '127.0.0.1' ([int] $dbPort)) { Log 'Đã bật MySQL.' 'DarkGreen'; Clear-Comp 'mysql' }
                else { Fail-Comp 'mysql' "Không thể chạy MySQL: service đã bật nhưng cổng $dbPort không mở. Xem mysqld.log trong C:\ProgramData\QLBH\mysql." }
            }
            catch { Log ('Service không bật được (' + $_.Exception.Message + '). Đang chẩn đoán nguyên nhân ...') 'DarkOrange'; Set-Comp 'mysql' 'working' 'Service không bật được, đang chẩn đoán và sửa ...'; Invoke-RepairMySql; return }
        }
        else {
            Set-Comp 'mysql' 'working' 'Đang dừng MySQL ...'
            Stop-Service QLBHMySQL -Force -ErrorAction Stop; Log 'Đã dừng MySQL.' 'DarkOrange'; Clear-Comp 'mysql'
        }
    } catch { Fail-Comp 'mysql' ("Lỗi MySQL (mã " + (Format-HResult $_.Exception) + '): ' + $_.Exception.Message) }
    Request-Refresh
}
function Restart-BgTasks {
    $script:LogComp = 'tasks'; $failed = @()
    foreach ($n in $script:BgTasks) {
        if (Get-ScheduledTask -TaskName $n -ErrorAction SilentlyContinue) {
            Set-Comp 'tasks' 'working' "Đang khởi động lại: $n ..."
            try { Stop-ScheduledTask -TaskName $n -ErrorAction SilentlyContinue; Start-ScheduledTask -TaskName $n -ErrorAction Stop; Log "Đã khởi động lại: $n" 'DarkGreen' }
            catch { $failed += $n; Log ("Không thể khởi động lại $n (mã " + (Format-HResult $_.Exception) + '): ' + $_.Exception.Message) 'Firebrick' }
        }
    }
    if ($failed.Count) { Set-Comp 'tasks' 'error' ('Không thể khởi động lại: ' + ($failed -join ', ') + '. Bấm vào dòng này để xem lỗi.') $true } else { Clear-Comp 'tasks' }
    Request-Refresh
}

# ---------- HTTPS cho điện thoại / camera ----------
function Export-Cert {
    $script:LogComp = 'https'
    $thumb = Export-QlbhRootCa -ProjectRoot $script:Root
    if (-not $thumb) { Fail-Comp 'https' 'Không thể xuất chứng chỉ: chưa có chứng chỉ gốc. Hãy bấm "Bật / cập nhật HTTPS" và để web chạy vài giây.'; return }
    Log "Đã xuất chứng chỉ gốc (public\certs\rootCA.crt, rootCA.cer, qlbh-lan-ca.mobileconfig). Mã: $thumb" 'DarkGreen'
    $state = Get-QlbhState; $ip = @(Get-CachedIps) | Select-Object -First 1
    if ($state -and $ip) {
        Log "Trên điện thoại (cùng Wi-Fi) mở:  http://${ip}:$($state.port)/huong-dan.html  -> tải và cài chứng chỉ, rồi vào HTTPS." 'Black'
        Log '  iPhone: Cài đặt > Đã tải về hồ sơ > Cài đặt; rồi Cài đặt chung > Giới thiệu > Cài đặt tin cậy chứng nhận > bật.' 'Gray'
        Log '  Android: Cài đặt > Bảo mật > Cài chứng chỉ > Chứng chỉ CA, chọn file rootCA.crt vừa tải.' 'Gray'
    }
}
function Enable-Https {
    $script:LogComp = 'https'
    $state = Get-QlbhState
    if (-not $state) { Fail-Comp 'https' 'Không thể bật HTTPS: chưa cấu hình FrankenPHP.'; return }
    Set-Comp 'https' 'working' 'Đang bật HTTPS: tạo cấu hình theo IP hiện tại ...'
    Log 'Tạo lại cấu hình HTTPS theo IP hiện tại ...'
    $script:ipAt = $null
    $https = Write-QlbhCaddyfile -ProjectRoot $script:Root -Port ([int] $state.port) -Https $true -ConfigRoot (Split-Path $state.caddyfile -Parent)
    if (@($https.ips).Count -eq 0) { Fail-Comp 'https' 'Không thể bật HTTPS: không tìm thấy IP LAN. Hãy kết nối mạng rồi thử lại.'; return }
    Set-QlbhState @{ https = $true; https_port = $https.port; https_ips = @($https.ips) }
    if (Ensure-QlbhFirewall -Ports @([int] $state.port, $https.port)) { Log "Đã mở tường lửa cổng $($state.port) và $($https.port) cho mạng nội bộ." 'DarkGreen' }
    else { Log 'Chưa mở tường lửa (cần Administrator).' 'DarkOrange' }
    Set-Comp 'https' 'working' 'Đang bật HTTPS: khởi động lại web ...'
    Stop-Web; $webOk = Start-Web
    $script:LogComp = 'https'
    Set-Comp 'https' 'working' 'Đang bật HTTPS: chờ tạo chứng chỉ ...'
    Log 'Chờ Caddy tạo chứng chỉ ...'
    for ($i = 0; $i -lt 30 -and -not (Test-Path -LiteralPath $script:QlbhRootCaPath); $i++) { Start-Sleep -Milliseconds 500 }
    if (-not $webOk) { Fail-Comp 'https' 'Không thể bật HTTPS: web không chạy lại được (xem dòng Web).' }
    elseif (-not (Test-Path -LiteralPath $script:QlbhRootCaPath)) { Fail-Comp 'https' 'Không thể bật HTTPS: chưa tạo được chứng chỉ gốc sau 15 giây.' }
    else { Set-Comp 'https' 'working' 'Đang bật HTTPS: xuất chứng chỉ cho điện thoại ...'; Export-Cert; Clear-Comp 'https' }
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
    if (-not $state -or -not (Test-Path -LiteralPath $state.php_cli)) { return [pscustomobject]@{ Code = -1; Out = 'Thiếu php.exe của FrankenPHP (bấm nút "Cài web" để tải lại runtime).' } }
    Push-Location $script:Root
    try { $out = & $state.php_cli -c $state.php_ini artisan @ArgList 2>&1 | Out-String; return [pscustomobject]@{ Code = $LASTEXITCODE; Out = $out } } finally { Pop-Location }
}
function Invoke-ArtisanAction([string[]] $ArgList) {
    if (-not (Get-QlbhState)) { Log 'Chưa cấu hình FrankenPHP.' 'Firebrick'; return }
    $r = Invoke-ArtisanSync $ArgList
    if ($r.Out.Trim()) { Log $r.Out.TrimEnd() }
    if ($r.Code -ne 0) { Log "Lệnh artisan thất bại (mã $($r.Code))." 'Firebrick' } else { Log 'Hoàn tất.' 'DarkGreen' }
}
# ---------- cài đặt / điều khiển nâng cao (chạy ở luồng nền, in tiến trình ra nhật ký) ----------
function Invoke-InstallWeb([int] $Port = 80) {
    if (-not (Test-QlbhAdmin)) { Log 'Cần quyền Administrator. Đóng cửa sổ, mở lại bằng QLBH-Manager.bat.' 'Firebrick'; return }
    if (-not (Test-CanInstall)) { Log 'Không có Internet và không thấy gói offline (thư mục offline): cần một trong hai để cài FrankenPHP.' 'Firebrick'; return }
    $script:LogComp = 'web'; Set-Comp 'web' 'working' "Đang cài web (FrankenPHP, cổng $Port): tải và giải nén ..."
    # Đã cài là chạy thật: luôn production + tác vụ tự chạy cùng Windows (script cài tự bật mặc định).
    $a = @('-Port', [string] $Port)
    Log "Cài / cập nhật FrankenPHP (cổng $Port) - tiến trình hiện bên dưới, vui lòng chờ ..." 'Black'
    $code = Invoke-ScriptLogged (Join-Path $script:Root 'scripts\install-windows-frankenphp.ps1') $a
    if ($code -eq 0) { Log 'Cài web xong.' 'DarkGreen'; Clear-Comp 'web' } else { Fail-Comp 'web' "Cài web thất bại (mã lỗi $code). Bấm vào dòng này để xem chi tiết." }
    Request-Refresh
}
function Invoke-InstallMySql {
    if (-not (Test-QlbhAdmin)) { Log 'Cần quyền Administrator. Mở lại bằng QLBH-Manager.bat.' 'Firebrick'; return }
    $script:LogComp = 'mysql'; Set-Comp 'mysql' 'working' 'Đang cài MySQL (tải và cài đặt, có thể vài phút) ...'
    $mp = Get-MySqlPaths
    if ((Test-Path -LiteralPath $mp.Server) -or (Test-Path -LiteralPath (Join-Path $mp.Data 'ibdata1'))) { Log 'Đã có MySQL/dữ liệu trên máy: chuyển sang chẩn đoán và sửa (giữ nguyên dữ liệu).' 'Black'; Invoke-RepairMySql; return }
    if (-not (Test-CanInstall)) { Log 'Không có Internet và không thấy gói offline (thư mục offline): cần một trong hai để cài MySQL.' 'Firebrick'; return }
    try {
        if (-not (Test-VcRuntime)) { Doing 'Cài Visual C++ Runtime trước ...'; [void](Install-VcRuntime) }
        $port = Get-EnvValue 'DB_PORT'; if (-not $port) { $port = '3307' }
        $msg = @(Install-QlbhMySql -Port ([int] $port)) | Select-Object -Last 1
        Log ([string] $msg) 'DarkGreen'
        if ((Get-QlbhState) -and (Test-Path -LiteralPath (Join-Path $script:Root 'vendor\autoload.php'))) {
            $m = Invoke-ArtisanSync @('migrate', '--force', '--no-interaction')
            if ($m.Code -eq 0) { Log 'Đã chạy migrate tạo bảng cho database mới.' 'DarkGreen' } else { Log ('migrate lỗi: ' + $m.Out.Trim()) 'Firebrick' }
        }
        Clear-Comp 'mysql'
    } catch { Fail-Comp 'mysql' ('Không thể cài MySQL (mã ' + (Format-HResult $_.Exception) + '): ' + $_.Exception.Message) }
    Request-Refresh
}
function Invoke-RepairMySql {
    if (-not (Test-QlbhAdmin)) { Log 'Cần quyền Administrator. Mở lại bằng QLBH-Manager.bat.' 'Firebrick'; return }
    $port = Get-EnvValue 'DB_PORT'; if (-not $port) { $port = '3307' }
    $script:LogComp = 'mysql'; Set-Comp 'mysql' 'working' 'Đang chẩn đoán và sửa MySQL (giữ nguyên dữ liệu) ...'
    Log 'Sửa / cài lại MySQL (giữ nguyên dữ liệu). Chẩn đoán từng bước ...' 'Black'
    try {
        $r = Repair-MySql -Port ([int] $port) -Online (Test-CanInstall)
        if ($r.Port -ne [int] $port -and (Test-Path -LiteralPath (Join-Path $script:Root 'vendor\autoload.php'))) { [void](Invoke-ArtisanSync @('config:clear', '--no-interaction')) }
        if ($r.Ok) {
            Log ('MySQL đã chạy (cổng ' + $r.Port + ').') 'DarkGreen'; Clear-Comp 'mysql'
            if ($r.NeedMigrate -and (Test-Path -LiteralPath (Join-Path $script:Root 'vendor\autoload.php'))) {
                $m = Invoke-ArtisanSync @('migrate', '--force', '--no-interaction')
                if ($m.Code -eq 0) { Log 'Đã chạy migrate tạo bảng cho database mới.' 'DarkGreen' } else { Log ('migrate lỗi: ' + $m.Out.Trim()) 'Firebrick' }
            }
        } else {
            if ($r.Output) { foreach ($l in ($r.Output -split "`r?`n")) { if ($l.Trim()) { Log ('      | ' + $l) 'Gray' } } }
            Fail-Comp 'mysql' ('Không thể chạy MySQL [' + $r.Kind + ']: ' + $r.Message)
            foreach ($l in ($r.How -split "`r?`n")) { if ($l.Trim()) { Log ('      → ' + $l) 'DarkOrange' } }
        }
    } catch { Fail-Comp 'mysql' ('Lỗi khi sửa MySQL (mã ' + (Format-HResult $_.Exception) + '): ' + $_.Exception.Message) }
    Request-Refresh
}
function Invoke-InstallCamera {
    if (-not (Test-CanInstallCamera)) { Log 'Không có Internet và không thấy gói offline Camera AI (offline\camera): cần Python, thư viện AI (OpenVINO...), FFmpeg, MediaMTX.' 'Firebrick'; return }
    $script:LogComp = 'camera'; Set-Comp 'camera' 'working' 'Đang cài Camera AI (tải Python, model, FFmpeg ... 10+ phút lần đầu) ...'
    $desired = Get-CameraDesired
    Log 'Cài Camera AI (có thể 10+ phút lần đầu) - tiến trình hiện bên dưới ...' 'Black'
    $code = Install-CameraPlatform ($desired -ne $true)
    if ($code -eq 0) { Log 'Cài Camera AI xong. Bật nhận diện trong QLBH > Cài đặt > Camera (thêm camera RTSP, bấm Lưu) để dịch vụ tự chạy.' 'DarkGreen'; Clear-Comp 'camera' }
    else { Fail-Comp 'camera' "Cài Camera AI thất bại (mã lỗi $code). Bấm vào dòng này để xem chi tiết." }
    Request-Refresh
}
function Invoke-CameraAction([string] $Action) {
    $script:LogComp = 'camera'
    $isStart = ($Action -eq 'Start')
    Set-Comp 'camera' 'working' $(if ($isStart) { 'Đang chạy Camera AI ...' } else { 'Đang dừng Camera AI ...' })
    $code = Invoke-CameraControl $Action
    $up = $false
    for ($i = 1; $i -le 20; $i++) {
        $up = Test-Tcp '127.0.0.1' 9070 500
        if ($up -eq $isStart) { break }
        Set-Comp 'camera' 'working' ($(if ($isStart) { 'Đang chạy Camera AI: chờ cổng 9070 mở' } else { 'Đang dừng Camera AI: chờ cổng 9070 đóng' }) + " ($([int]($i * 1.5))/30 giây) ...")
        Start-Sleep -Milliseconds 1000
    }
    if ($isStart -and -not $up) {
        $why = switch ($code) { 2 { 'Camera AI chưa được cài.' } 3 { 'chưa có camera-intelligence\config.yaml (vào QLBH > Cài đặt > Camera).' } default { "mã thoát $code" } }
        Fail-Comp 'camera' "Không thể chạy Camera AI: cổng 9070 không mở ($why)."
    }
    elseif (-not $isStart -and $up) { Fail-Comp 'camera' 'Không thể dừng Camera AI: cổng 9070 vẫn mở (có thể tự bật lại theo Cài đặt QLBH).' }
    else { Log $(if ($isStart) { 'Camera AI đã chạy (cổng 9070).' } else { 'Đã dừng Camera AI.' }) 'DarkGreen'; Clear-Comp 'camera' }
    Request-Refresh
}
function Get-QueueWorkerMode {
    $installed = [bool] (Get-ScheduledTask -TaskName 'QLBH Queue Worker' -ErrorAction SilentlyContinue)
    $conn = [string] (Get-EnvValue 'QUEUE_CONNECTION')
    return [pscustomobject]@{ Installed = $installed; Connection = $conn }
}
function Invoke-QueueWorker([string] $Action) {
    if (-not (Test-QlbhAdmin)) { Log 'Cần quyền Administrator. Đóng cửa sổ, mở lại bằng QLBH-Manager.bat.' 'Firebrick'; return }
    $script:LogComp = 'tasks'
    $remove = ($Action -eq 'Remove')
    Set-Comp 'tasks' 'working' $(if ($remove) { 'Đang gỡ Queue Worker ...' } else { 'Đang cài Queue Worker ...' })
    $a = @(); if ($remove) { $a += '-Remove' }
    $code = Invoke-ScriptLogged (Join-Path $script:Root 'scripts\install-windows-queue.ps1') $a
    if ($code -eq 0) { Log $(if ($remove) { 'Đã gỡ Queue Worker (xuất file chạy trực tiếp như trước).' } else { 'Đã cài Queue Worker: xuất file chạy nền.' }) 'DarkGreen'; Clear-Comp 'tasks' }
    else { Fail-Comp 'tasks' ('Queue Worker: ' + $(if ($remove) { 'gỡ' } else { 'cài' }) + " thất bại (mã lỗi $code). Bấm vào dòng này để xem chi tiết.") }
    Request-Refresh
}
function Invoke-RebuildFrontend {
    if (-not (Test-Internet)) { Log 'Không có Internet.' 'Firebrick'; return }
    try { if (Invoke-FrontendBuild) { Log 'Đã build giao diện (public\build).' 'DarkGreen' } else { Log 'Build xong nhưng chưa thấy public\build\manifest.json.' 'Firebrick' } }
    catch { Log ('Lỗi: ' + $_.Exception.Message) 'Firebrick' }
    Request-Refresh
}
function Invoke-ReinstallVendor {
    if (-not (Test-CanInstall)) { Log 'Không có Internet và không thấy gói offline (offline\vendor.zip).' 'Firebrick'; return }
    try { [void](Invoke-ComposerInstall); Log 'Đã cài thư viện PHP (composer install).' 'DarkGreen' } catch { Log ('Lỗi: ' + $_.Exception.Message) 'Firebrick' }
    Request-Refresh
}
# Tắt chương trình khác đang chiếm cổng web (Apache/nginx của Laragon, IIS ...).
function Release-WebPort {
    $state = Get-QlbhState
    if (-not $state) { Log 'Chưa cấu hình FrankenPHP.' 'Firebrick'; return }
    $owner = Get-PortOwner ([int] $state.port)
    if (-not $owner) { Log "Cổng $($state.port) đang trống." 'DarkGreen'; Request-Refresh; return }
    if ($owner -match '^(httpd|nginx|caddy|php-cgi|apache)') {
        Get-Process -Name $owner -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
        Log "Đã tắt '$owner' đang chiếm cổng $($state.port). Nếu nó tự bật lại (Laragon): thoát Laragon hoặc gỡ nó." 'DarkGreen'
    }
    elseif ($owner -eq 'System') {
        try { Stop-Service W3SVC -Force -ErrorAction Stop; Log 'Đã dừng IIS (World Wide Web Publishing). Muốn không tự bật lại: services.msc > World Wide Web Publishing Service > Disabled.' 'DarkGreen' }
        catch { Log "Cổng $($state.port) bị Windows (System/http.sys) giữ. Mở PowerShell Administrator, chạy: net stop http /y  rồi thử lại; hoặc đổi cổng web." 'DarkOrange' }
    }
    else { Log "Cổng $($state.port) bị '$owner' chiếm. Tắt chương trình đó (Task Manager) hoặc đổi 'Cổng HTTP' rồi bấm Áp dụng." 'DarkOrange' }
    Request-Refresh
}
function Remove-LegacyCameraStack {
    $t = Get-ScheduledTask -TaskName 'QLBH Camera Stack' -ErrorAction SilentlyContinue
    if (-not $t) { Log 'Không có tác vụ camera cũ.' 'Gray'; return }
    try {
        Stop-ScheduledTask -TaskName 'QLBH Camera Stack' -ErrorAction SilentlyContinue
        Unregister-ScheduledTask -TaskName 'QLBH Camera Stack' -Confirm:$false -ErrorAction Stop
        Log "Đã gỡ tác vụ cũ 'QLBH Camera Stack'." 'DarkGreen'
    } catch { Log ('Không gỡ được (cần Administrator): ' + $_.Exception.Message) 'Firebrick' }
    Request-Refresh
}
function Show-LastError {
    $groups = @(Get-LogErrors 1440)
    if ($groups.Count -eq 0) { Log 'Không có lỗi trong laravel.log 24 giờ qua (hoặc đã được tự sửa).' 'DarkGreen'; return }
    Log "Lỗi trong laravel.log (24 giờ qua): $($groups.Count) nhóm" 'Firebrick'
    foreach ($g in $groups) {
        $title = 'Lỗi khác'; if ($g.Rule) { $title = $g.Rule.Title }
        Log ('  • {0} - {1} lần, gần nhất {2}' -f $title, $g.Count, (Format-Age $g.Last)) 'Firebrick'
        Log ('      ' + $g.Sample) 'Gray'
        if ($g.Rule) { Log ('      → ' + $g.Rule.Hint) 'DarkOrange' }
    }
    Log 'Bấm "Kiểm tra & tự sửa lỗi" để tự xử lý những lỗi có thể sửa tự động.' 'Black'
}

# ---------- kiểm tra và tự sửa lỗi ----------
# Khung "tiến trình" trên cùng: mỗi bước chỉ hiện khi bắt đầu chạy; bước đang chạy hiện thêm "kiểm tra gì" và "đang làm gì".
$script:StepList = New-Object System.Collections.ArrayList
$script:StepCur = $null
function Publish-Steps {
    if (-not $script:Sync) { return }
    $copy = @(); foreach ($x in $script:StepList) { $copy += [pscustomobject]@{ N = $x.N; Total = $x.Total; Title = $x.Title; Check = $x.Check; State = $x.State; Detail = $x.Detail } }
    $script:Sync.Steps = $copy
    $script:Sync.StepsStamp = [guid]::NewGuid().ToString()
}
function Steps-Reset {
    $script:StepList = New-Object System.Collections.ArrayList; $script:StepCur = $null
    if ($script:Sync) { $script:Sync.Todo = @(); $script:Sync.StepsRunning = $true }
    Publish-Steps
}
function Cut([string] $t, [int] $n = 110) { $t = ([string] $t) -replace '\s+', ' '; if ($t.Length -gt $n) { return $t.Substring(0, $n) + ' ...' } else { return $t } }
function Step-End {
    $c = $script:StepCur; if (-not $c) { return }
    if ($c.Bad -gt 0) { $c.State = 'bad'; $c.Detail = 'Có lỗi: ' + (Cut $c.LastBad) + $(if ($c.Bad -gt 1) { " (+$($c.Bad - 1) lỗi khác)" } else { '' }) }
    elseif ($c.Warn -gt 0) { $c.State = 'warn'; $c.Detail = 'Cần chú ý: ' + (Cut $c.LastWarn) }
    else { $c.State = 'ok'; $c.Detail = 'Ổn' + $(if ($c.Fixed -gt 0) { ", đã tự sửa $($c.Fixed) mục" } else { '' }) }
    $script:StepCur = $null; Publish-Steps
    if ($script:LogComp -ne 'general') {
        if ($c.Bad -gt 0) { Set-Comp $script:LogComp 'error' ('Lỗi: ' + (Cut $c.LastBad 120) + ' Bấm vào dòng này để xem nhật ký.') $true } else { Clear-Comp $script:LogComp }
    }
    $script:LogComp = 'general'
}
# Bước kiểm tra nào ứng với dòng trạng thái nào (các bước còn lại ghi vào nhật ký "Hệ thống").
$script:StepComp = @{ 2 = 'web'; 7 = 'mysql'; 8 = 'https'; 9 = 'camera' }
function Step-Begin([int] $N, [int] $Total, [string] $Title, [string] $Check) {
    Step-End
    $script:LogComp = 'general'; if ($script:StepComp.ContainsKey($N)) { $script:LogComp = $script:StepComp[$N] }
    if ($script:LogComp -ne 'general') { Set-Comp $script:LogComp 'checking' ("Đang kiểm tra [$N/$Total]: " + (Cut $Check 70)) }
    $c = [pscustomobject]@{ N = $N; Total = $Total; Title = $Title; Check = $Check; State = 'running'; Detail = 'Đang bắt đầu ...'; Ok = 0; Warn = 0; Bad = 0; Fixed = 0; LastBad = ''; LastWarn = '' }
    [void] $script:StepList.Add($c); $script:StepCur = $c
    Log ("[{0}/{1}] {2}" -f $N, $Total, $Title) 'Black'
    Publish-Steps
}
function Chk([string] $Text) { if ($script:StepCur) { $script:StepCur.Detail = 'Đang kiểm tra: ' + $Text; Publish-Steps; if ($script:LogComp -ne 'general') { Set-Comp $script:LogComp 'checking' ('Đang kiểm tra: ' + $Text) } } }
function Doing([string] $Text) { Log "  … $Text" 'RoyalBlue'; if ($script:StepCur) { $script:StepCur.Detail = 'Đang làm: ' + (Cut $Text 90); Publish-Steps; if ($script:LogComp -ne 'general') { Set-Comp $script:LogComp 'working' ('Đang xử lý: ' + (Cut $Text 90)) } } }
function Step-Note([string] $Kind, [string] $Text) {
    $c = $script:StepCur; if (-not $c) { return }
    switch ($Kind) { 'ok' { $c.Ok++ } 'warn' { $c.Warn++; $c.LastWarn = $Text } 'bad' { $c.Bad++; $c.LastBad = $Text } 'fixed' { $c.Fixed++ } }
    if ($Kind -eq 'fixed') { $c.Detail = 'Đã tự sửa: ' + (Cut $Text 90) } elseif ($Kind -ne 'info') { $c.Detail = Cut $Text 100 }
    Publish-Steps
}
function Ok([string] $t) { Log "  ✓ $t" 'DarkGreen'; Step-Note 'ok' $t }
function Info([string] $t) { Log "  ○ $t" 'Gray'; Step-Note 'info' $t }
function Warn([string] $t) { Log "  ! $t" 'DarkOrange'; Step-Note 'warn' $t }
function Fixed([string] $t) { Log "  ⚙ Đã tự sửa: $t" 'RoyalBlue'; Step-Note 'fixed' $t }
# $How = hướng dẫn làm tay cụ thể (mỗi dòng một bước); được in ngay dưới lỗi và gom lại ở cuối.
function Bad([string] $t, [string] $How = '') {
    $script:Problems++
    Log "  ✗ $t" 'Firebrick'
    Step-Note 'bad' $t
    if ($How) { foreach ($l in ($How -split "`r?`n")) { if ($l.Trim()) { Log "      → $l" 'DarkOrange' } } }
    if ($null -ne $script:Todo) { [void] $script:Todo.Add($(if ($How) { "$t`r`n$How" } else { $t })) }
}
function Repair-ByRule([string] $Id) {
    $state = Get-QlbhState
    switch ($Id) {
        'ssl' { if (Repair-Ssl) { $script:NeedWebRestart = $true }; return ((Test-PhpSsl).Result -eq 'ok') }
        'db-down' {
            if (-not (Test-QlbhAdmin)) { return $false }
            if ($script:MySqlRepairResult) { return [bool] $script:MySqlRepairResult.Ok }
            $p = Get-EnvValue 'DB_PORT'; if (-not $p) { $p = '3307' }
            $r = Repair-MySql -Port ([int] $p) -Online (Test-CanInstall)
            return [bool] $r.Ok
        }
        'db-missing' { return (Ensure-Database) }
        'driver' {
            Set-QlbhPhpIniBlock -RuntimeBin (Split-Path $state.php_cli -Parent) -PhpIni $state.php_ini
            $script:NeedWebRestart = $true
            return (@(Get-QlbhMissingExtensions -PhpCli $state.php_cli -PhpIni $state.php_ini).Count -eq 0)
        }
        'vite' { if (-not (Test-Internet)) { return $false }; return (Invoke-FrontendBuild) }
        'appkey' { $k = Invoke-ArtisanSync @('key:generate', '--force', '--no-interaction'); return ($k.Code -eq 0) }
        'perm' { return (Repair-StoragePerms) }
        'vendor' { if (-not (Test-CanInstall)) { return $false }; return (Invoke-ComposerInstall) }
        default { return $false }
    }
}

# ---------- Trợ giúp hệ thống (QLBH Helper): đổi IP / khởi động lại / tắt máy từ trang Cài đặt > Mạng & máy chủ ----------
# Manager chạy bằng quyền Administrator nên tự cài và tự cập nhật trợ giúp, người dùng không cần bấm cai-tro-giup-windows.bat.
function Get-HelperStatus {
    $base = Join-Path $env:ProgramData 'QLBH'
    $r = [pscustomobject]@{ Ok = $false; Reason = '' }
    $task = Get-ScheduledTask -TaskName 'QLBH Helper' -ErrorAction SilentlyContinue
    if (-not $task) { $r.Reason = "chưa có tác vụ 'QLBH Helper'"; return $r }
    foreach ($n in 'windows-network.ps1', 'windows-helper.ps1') {
        $src = Join-Path $script:Root "scripts\$n"; $dst = Join-Path $base "bin\$n"
        if (-not (Test-Path -LiteralPath $dst)) { $r.Reason = "thiếu $dst"; return $r }
        if ((Test-Path -LiteralPath $src) -and ((Get-FileHash -LiteralPath $src -Algorithm SHA256).Hash -ne (Get-FileHash -LiteralPath $dst -Algorithm SHA256).Hash)) { $r.Reason = "$n đã cũ so với bản trong thư mục QLBH"; return $r }
    }
    if (-not (Test-Path -LiteralPath (Join-Path $base 'inbox'))) { $r.Reason = 'thiếu thư mục inbox'; return $r }
    $appDir = Join-Path $base 'app_dir.txt'
    if (-not (Test-Path -LiteralPath $appDir) -or (([IO.File]::ReadAllText($appDir)).Trim() -ne $script:Root.TrimEnd('\'))) { $r.Reason = 'app_dir.txt không khớp thư mục QLBH'; return $r }
    if ($task.State -eq 'Disabled') { $r.Reason = 'tác vụ đang bị tắt'; return $r }
    $r.Ok = $true
    return $r
}
# Trả về $true khi trợ giúp đã sẵn sàng (đã có sẵn hoặc vừa tự cài). Không cần Internet.
function Ensure-QlbhHelper {
    $st = Get-HelperStatus
    if ($st.Ok) {
        if ((Get-ScheduledTask -TaskName 'QLBH Helper' -ErrorAction SilentlyContinue).State -ne 'Running') { try { Start-ScheduledTask -TaskName 'QLBH Helper' -ErrorAction Stop } catch { } }
        return $true
    }
    if (-not (Test-QlbhAdmin)) { Log "Trợ giúp hệ thống chưa sẵn sàng ($($st.Reason)) nhưng Manager không chạy bằng Administrator nên chưa tự cài được. Mở lại bằng QLBH-Manager.bat (chọn Yes)." 'DarkOrange'; return $false }
    $installer = Join-Path $script:Root 'scripts\install-windows-helper.ps1'
    if (-not (Test-Path -LiteralPath $installer)) { Log "Thiếu file $installer, không cài được trợ giúp." 'Firebrick'; return $false }
    Log "Đang tự cài trợ giúp hệ thống (đổi IP, khởi động lại, tắt máy từ web) - $($st.Reason) ..." 'RoyalBlue'
    $out = & powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $installer 2>&1 | Out-String
    $code = $LASTEXITCODE
    $after = Get-HelperStatus
    if ($after.Ok) { Log "  ⚙ Đã tự cài trợ giúp hệ thống: trang Cài đặt > Mạng & máy chủ dùng được." 'RoyalBlue'; return $true }
    Log ("Không cài được trợ giúp hệ thống (mã $code, $($after.Reason)): " + (($out -split "`r?`n" | Where-Object { $_.Trim() } | Select-Object -Last 3) -join ' | ')) 'Firebrick'
    return $false
}

function Invoke-Doctor {
    $script:Problems = 0; $script:NeedWebRestart = $false; $script:MySqlRepairResult = $null
    $script:Todo = New-Object System.Collections.ArrayList
    $script:FixedIds = New-Object System.Collections.ArrayList
    $script:Cache = @{}
    if ($script:Sync) { $script:Sync.ClearCache = $true }
    Steps-Reset
    $script:LogComp = 'general'
    Log '===== KIỂM TRA & TỰ SỬA LỖI =====' 'Black'
    $admin = Test-QlbhAdmin
    $online = $false
    $state = $null
    try {
        # ---- 1. Máy tính ----
        Step-Begin 1 9 'Máy tính' 'Quyền Administrator · Internet · dung lượng ổ đĩa · Visual C++ Runtime'
        try {
            Chk 'quyền Administrator'; if ($admin) { Ok 'Đang chạy bằng quyền Administrator' } else { Warn 'Không phải Administrator: không tự cài/sửa dịch vụ, tường lửa được. Đóng cửa sổ rồi mở lại bằng QLBH-Manager.bat.' }
            Chk 'kết nối Internet / gói cài offline'; $hasPack = Test-OfflineBundle; $hasNet = Test-Internet; $online = ($hasPack -or $hasNet)
            if ($hasPack -and -not $hasNet) { Ok 'Không có Internet nhưng có gói cài offline (thư mục offline): tự cài được thành phần còn thiếu' }
            elseif ($online) { Ok 'Có Internet (tự tải được thành phần còn thiếu)' }
            else { Warn 'Không có Internet và không có gói offline: chỉ kiểm tra được, chưa tự cài thành phần thiếu.' }
            Chk 'dung lượng ổ đĩa trống'; $free = Get-FreeGB
            if ($free -lt 2) { Bad "Ổ đĩa chỉ còn $free GB trống." 'Giải phóng ít nhất 5 GB (xóa file tạm, bản sao lưu cũ) rồi bấm lại.' } else { Ok "Ổ đĩa còn $free GB trống" }
            Chk 'Visual C++ Runtime'; if (Test-VcRuntime) { Ok 'Có Microsoft Visual C++ Runtime' }
            elseif ($admin -and $online) {
                Doing 'Thiếu Visual C++ Runtime, đang tải và cài ...'
                $reboot = Install-VcRuntime; Fixed 'cài Visual C++ Runtime (x64)'
                if ($reboot) { Warn 'Windows yêu cầu khởi động lại máy để hoàn tất Visual C++.' }
            }
            else { Bad 'Thiếu Microsoft Visual C++ Runtime (MySQL, PHP, Python cần).' "Mở QLBH-Manager.bat (Administrator) khi có Internet rồi bấm lại.`r`nHoặc tải https://aka.ms/vs/17/release/vc_redist.x64.exe và chạy." }
        } catch { Bad ('Lỗi khi kiểm tra máy: ' + $_.Exception.Message) }

        # ---- 2. FrankenPHP + PHP ----
        Step-Begin 2 9 'Web server (FrankenPHP + PHP)' 'frankenphp.exe · php.exe · các extension PHP (curl, mbstring, pdo_mysql, gd, intl, zip ...)'
        $state = Get-QlbhState
        if (-not $state -or -not (Test-Path -LiteralPath $state.runtime) -or -not (Test-Path -LiteralPath $state.php_cli)) {
            if ($admin -and $online) {
                Doing 'Chưa đủ FrankenPHP/php.exe, đang tải và cài lại (khoảng 100 MB) ...'
                $port = 8080; if (-not (Get-PortOwner 80)) { $port = 80 }
                Invoke-InstallWeb -Port $port
                $state = Get-QlbhState
                if ($state -and (Test-Path -LiteralPath $state.runtime)) { Fixed "cài FrankenPHP (cổng $port)" }
            }
            if (-not $state -or -not (Test-Path -LiteralPath $state.runtime) -or -not (Test-Path -LiteralPath $state.php_cli)) {
                Bad 'Chưa cài đủ FrankenPHP (thiếu frankenphp.exe hoặc php.exe).' "Mở QLBH-Manager.bat bằng Administrator, máy có Internet, rồi bấm nút 'Cài web' (hoặc bấm lại nút này).`r`nCài tay: powershell -ExecutionPolicy Bypass -File C:\QLBH\scripts\install-windows-frankenphp.ps1 -Port 80"
                return
            }
        }
        Ok 'Có frankenphp.exe'
        if (-not (Test-Path -LiteralPath $state.php_cli)) { Bad 'Không thấy php.exe đi kèm FrankenPHP.' "Bấm 'Cài / cập nhật FrankenPHP' để tải lại runtime."; return }
        Ok 'Có php.exe đi kèm'
        try {
            Chk 'extension PHP (chạy thử php.exe)'; $miss = @(Get-QlbhMissingExtensions -PhpCli $state.php_cli -PhpIni $state.php_ini)
            if ($miss.Count) {
                Set-QlbhPhpIniBlock -RuntimeBin (Split-Path $state.php_cli -Parent) -PhpIni $state.php_ini
                $miss = @(Get-QlbhMissingExtensions -PhpCli $state.php_cli -PhpIni $state.php_ini)
                if ($miss.Count -eq 0) { Fixed 'ghi lại cấu hình extension PHP (php.ini)'; $script:NeedWebRestart = $true }
                else { Bad ('PHP thiếu extension: ' + ($miss -join ', ')) "Bản FrankenPHP trong máy thiếu file .dll.`r`nBấm 'Cài / cập nhật FrankenPHP' để tải lại." }
            } else { Ok 'PHP đủ extension (curl, mbstring, pdo_mysql, gd, intl, zip ...)' }
        } catch { Bad ('PHP không chạy được: ' + $_.Exception.Message) "Thường do thiếu Visual C++ Runtime hoặc runtime hỏng.`r`nCài https://aka.ms/vs/17/release/vc_redist.x64.exe rồi bấm 'Cài / cập nhật FrankenPHP'." }

        # ---- 3. Thư viện PHP, .env ----
        Step-Begin 3 9 'Thư viện PHP và cấu hình (.env)' 'thư mục vendor (composer) · file .env · APP_KEY'
        $envPath = Join-Path $script:Root '.env'
        try {
            if (-not (Test-Path -LiteralPath $envPath) -and (Test-Path -LiteralPath (Join-Path $script:Root '.env.example'))) {
                Copy-Item -LiteralPath (Join-Path $script:Root '.env.example') -Destination $envPath
                foreach ($kv in @(@('DB_CONNECTION', 'mysql'), @('DB_HOST', '127.0.0.1'), @('DB_PORT', '3307'), @('DB_DATABASE', 'qlbh'), @('DB_USERNAME', 'root'), @('DB_PASSWORD', ''))) { Set-EnvValue $kv[0] $kv[1] }
                Fixed 'tạo .env từ .env.example (MySQL 127.0.0.1:3307, database qlbh)'
            }
            Chk 'thư mục vendor'; $vendorOk = Test-Path -LiteralPath (Join-Path $script:Root 'vendor\autoload.php')
            if (-not $vendorOk) {
                if ($online) {
                    Doing 'Thiếu thư mục vendor, đang tải Composer và cài thư viện PHP (vài phút) ...'
                    [void](Invoke-ComposerInstall); Fixed 'cài xong thư mục vendor (composer install --no-dev)'
                } else { Bad 'Thiếu thư mục vendor và không có Internet để tải.' 'Có Internet rồi bấm lại; hoặc chép thư mục vendor từ máy khác cùng phiên bản.' }
            }
            if (Test-Path -LiteralPath (Join-Path $script:Root 'vendor\autoload.php')) { Ok 'Có thư mục vendor' }
            Chk 'file .env và APP_KEY'; if (-not (Test-Path -LiteralPath $envPath)) { Bad 'Thiếu file .env' "Chép .env.example thành .env trong C:\QLBH rồi bấm lại." }
            else {
                if (-not (Get-EnvValue 'APP_KEY') -and (Test-Path -LiteralPath (Join-Path $script:Root 'vendor\autoload.php'))) {
                    $k = Invoke-ArtisanSync @('key:generate', '--force', '--no-interaction')
                    if ($k.Code -eq 0) { Fixed 'tạo APP_KEY mới' } else { Bad 'Không tạo được APP_KEY.' 'Chạy tay: php artisan key:generate --force' }
                }
                if (Get-EnvValue 'APP_KEY') { Ok 'Có APP_KEY' }
                if ((Get-EnvValue 'APP_DEBUG') -eq 'true') { Warn "APP_DEBUG=true (chỉ để phát triển). Bấm Áp dụng ở dòng Cài đặt để chuyển sang chạy thật." }
            }
        } catch { Bad ('Không cài được thư viện PHP: ' + $_.Exception.Message) 'Kiểm tra Internet/DNS tới getcomposer.org và repo.packagist.org (proxy, diệt virus) rồi bấm lại.' }

        # ---- 4. HTTPS ra ngoài (cURL error 60) ----
        Step-Begin 4 9 'Kết nối HTTPS ra Internet (VietQR, tải dữ liệu)' 'chứng chỉ gốc cacert.pem · PHP gọi được api.vietqr.io (lỗi cURL 60)'
        try {
            Chk 'chứng chỉ gốc cacert.pem'; if (Repair-Ssl) { Fixed 'cài chứng chỉ gốc (cacert.pem) cho PHP và web - sửa lỗi cURL error 60'; $script:NeedWebRestart = $true; [void] $script:FixedIds.Add('ssl') }
            else { Ok 'PHP và web đã khai báo chứng chỉ gốc (cacert.pem)' }
        } catch { Warn ('Không tải được cacert.pem: ' + $_.Exception.Message) }
        if ($online) {
            Chk 'PHP gọi HTTPS ra ngoài (api.vietqr.io)'; $t = Test-PhpSsl
            if ($t.Result -eq 'ok') { Ok 'PHP gọi được HTTPS bên ngoài (api.vietqr.io)'; Set-ErrorIgnored @('ssl') }
            elseif ($t.Result -eq 'ssl') { Bad ('PHP vẫn lỗi chứng chỉ SSL: ' + $t.Detail) "Kiểm tra ngày giờ Windows đúng chưa (Settings > Time & language).`r`nTắt tính năng 'quét HTTPS/Web shield' của phần mềm diệt virus, hoặc proxy công ty.`r`nSau đó bấm lại." }
            elseif ($t.Result -eq 'network') { Warn ('Không tới được api.vietqr.io: ' + $t.Detail + ' (mạng/DNS/tường lửa chặn?)') }
            else { Warn ('Chưa kiểm tra được SSL: ' + $t.Detail) }
        }

        # ---- 5. Giao diện ----
        Step-Begin 5 9 'Giao diện web (public\build)' 'public\hot · public\build · model khuôn mặt cho trình duyệt'
        try {
            Chk 'public\hot và public\build'; $hot = Join-Path $script:Root 'public\hot'
            if (Test-Path -LiteralPath $hot) { Remove-Item -LiteralPath $hot -Force; Fixed 'xóa public\hot (file này làm trang tải giao diện từ máy chủ Vite dev nên bị trắng)' }
            if (-not (Test-Path -LiteralPath (Join-Path $script:Root 'public\build\manifest.json'))) {
                if ($online -and (Test-Path -LiteralPath (Join-Path $script:Root 'package.json'))) {
                    Doing 'Thiếu public\build, đang cài Node.js (nếu cần) và build giao diện (vài phút) ...'
                    if (Invoke-FrontendBuild) { Fixed 'build xong giao diện (public\build)' } else { Bad 'Build chạy xong nhưng vẫn thiếu public\build\manifest.json.' 'Mở cmd tại C:\QLBH, chạy: npm ci  rồi  npm run build  và đọc lỗi.' }
                } else { Bad 'Thiếu public\build (giao diện chưa build).' "Có Internet rồi bấm lại; hoặc chép thư mục public\build từ máy đã build." }
            }
            if (Test-Path -LiteralPath (Join-Path $script:Root 'public\build\manifest.json')) { Ok 'Có giao diện đã build (public\build)' }
            Chk 'model khuôn mặt cho trình duyệt'; if (Test-Path -LiteralPath (Join-Path $script:Root 'public\models\human\faceres.json')) { Ok 'Có model khuôn mặt cho trình duyệt (public\models\human)' }
            else { Warn 'Thiếu public\models\human (chỉ cần cho nhận diện khuôn mặt trên trình duyệt). Bảo trì > Build lại giao diện sẽ tự chép.' }
        } catch { Bad ('Không build được giao diện: ' + $_.Exception.Message) "Mở cmd tại C:\QLBH, chạy: npm ci  rồi  npm run build  và đọc lỗi.`r`nCần Node.js 20.19+ hoặc 22.12+ (https://nodejs.org)." }

        # ---- 6. Thư mục ghi dữ liệu ----
        Step-Begin 6 9 'Thư mục lưu dữ liệu' 'các thư mục storage · quyền ghi · liên kết public\storage'
        try {
            Chk 'các thư mục storage'; foreach ($rel in 'storage\logs', 'storage\framework\cache\data', 'storage\framework\sessions', 'storage\framework\views', 'storage\app\public', 'bootstrap\cache') {
                $dir = Join-Path $script:Root $rel
                if (-not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Force -Path $dir | Out-Null; Fixed "tạo thư mục $rel" }
            }
            Chk 'quyền ghi vào storage'; try { $probe = Join-Path $script:Root 'storage\logs\.probe'; [IO.File]::WriteAllText($probe, 'x'); Remove-Item -LiteralPath $probe -Force; Ok 'Thư mục storage ghi được' }
            catch { [void](Repair-StoragePerms); Bad 'Không ghi được vào storage.' "Đã thử cấp quyền; nếu vẫn lỗi: chuột phải thư mục C:\QLBH\storage > Properties > Security > cho nhóm Users quyền Modify." }
            if (-not (Test-Path -LiteralPath (Join-Path $script:Root 'public\storage')) -and (Test-Path -LiteralPath (Join-Path $script:Root 'vendor\autoload.php'))) {
                $l = Invoke-ArtisanSync @('storage:link', '--no-interaction')
                if ($l.Code -eq 0) { Fixed 'tạo liên kết public\storage (ảnh tải lên hiện được)' } else { Warn 'Chưa tạo được liên kết public\storage (ảnh tải lên có thể không hiện). Chạy bằng Administrator rồi bấm lại.' }
            }
        } catch { Bad ('Lỗi khi kiểm tra thư mục: ' + $_.Exception.Message) }

        # ---- 7. MySQL ----
        Step-Begin 7 9 'Cơ sở dữ liệu MySQL' 'service QLBHMySQL · cổng · cấu hình · dữ liệu · tài khoản đầu tiên'
        try {
            $dbPort = Get-EnvValue 'DB_PORT'; if (-not $dbPort) { $dbPort = '3306' }
            Chk 'service QLBHMySQL và cổng MySQL'; $svc = Get-Service -Name QLBHMySQL -ErrorAction SilentlyContinue
            $mp = Get-MySqlPaths
            $installed = (Test-Path -LiteralPath $mp.Server) -or (Test-Path -LiteralPath (Join-Path $mp.Data 'ibdata1'))
            if ($svc -and $svc.Status -eq 'Running' -and (Test-Tcp '127.0.0.1' ([int] $dbPort) 800)) { Ok "MySQL nhận kết nối ở cổng $dbPort" }
            elseif (-not $svc -and -not $installed) {
                $owner = Get-PortOwner ([int] $dbPort)
                if ($owner) { Bad "Chưa có service QLBHMySQL nhưng cổng $dbPort đang có '$owner' chiếm." "Nếu đó là MySQL cũ của bạn: sửa DB_PORT/DB_USERNAME/DB_PASSWORD trong C:\QLBH\.env cho khớp.`r`nNếu muốn dùng MySQL của QLBH: tắt chương trình đang chiếm cổng rồi bấm lại." }
                elseif (-not $admin) { Bad 'Chưa cài MySQL (cần quyền Administrator để cài).' 'Mở lại Manager bằng QLBH-Manager.bat (chọn Yes) rồi bấm lại.' }
                elseif (-not $online) { Bad 'Chưa cài MySQL và máy không có Internet.' 'Nối Internet rồi bấm lại: tự tải và cài MySQL 8.4 (khoảng 250 MB).' }
                else {
                    Doing 'Chưa có MySQL, đang tải và cài MySQL 8.4 (khoảng 250 MB, vài phút) ...'
                    $msg = @(Install-QlbhMySql -Port ([int] $dbPort)) | Select-Object -Last 1
                    Fixed ([string] $msg)
                    $m = Invoke-ArtisanSync @('migrate', '--force', '--no-interaction')
                    if ($m.Code -eq 0) { Fixed 'chạy migrate tạo bảng cho database mới' } else { Log ('      ' + $m.Out.Trim()) 'Firebrick' }
                    Ok "MySQL nhận kết nối ở cổng $dbPort"
                }
            }
            elseif (-not $admin) { Bad 'MySQL đang dừng hoặc lỗi (cần quyền Administrator để sửa).' 'Mở lại Manager bằng QLBH-Manager.bat (chọn Yes) rồi bấm lại.' }
            else {
                Doing 'MySQL chưa chạy. Chẩn đoán từng bước: file/thư viện, cổng, cấu hình, dữ liệu, service, chạy thử ...'
                $fix = Repair-MySql -Port ([int] $dbPort) -Online $online
                $script:MySqlRepairResult = $fix
                if ($fix.Port -ne [int] $dbPort) { $dbPort = [string] $fix.Port; [void](Invoke-ArtisanSync @('config:clear', '--no-interaction')) }
                if ($fix.Ok) {
                    Fixed 'MySQL đã chạy lại'
                    if ($fix.NeedMigrate) {
                        $m = Invoke-ArtisanSync @('migrate', '--force', '--no-interaction')
                        if ($m.Code -eq 0) { Fixed 'chạy migrate tạo bảng cho database mới' } else { Log ('      ' + $m.Out.Trim()) 'Firebrick' }
                    }
                    Ok "MySQL nhận kết nối ở cổng $dbPort"
                }
                else {
                    if ($fix.Output) { foreach ($l in ($fix.Output -split "`r?`n")) { if ($l.Trim()) { Log ('      | ' + $l) 'Gray' } } }
                    $label = 'CHƯA XÁC ĐỊNH ĐƯỢC NGUYÊN NHÂN'
                    switch ($fix.Kind) { 'library' { $label = 'LỖI THƯ VIỆN / BỘ CÀI' } 'data' { $label = 'LỖI DỮ LIỆU' } 'port' { $label = 'LỖI CỔNG' } 'config' { $label = 'LỖI CẤU HÌNH' } }
                    Bad ($label + ': ' + $fix.Message) $fix.How
                }
            }
        } catch { Bad ('Lỗi khi cài/kiểm tra MySQL: ' + $_.Exception.Message) }

        # ---- 7b. Khóa "đã cài đặt" có khớp với CSDL không ----
        try {
            Chk 'tài khoản đầu tiên trong CSDL'; $installedMark = Join-Path $script:Root 'storage\app\installed'
            $st = $null; if (Test-Tcp '127.0.0.1' ([int] $dbPort) 500) { $st = Get-AppDbState }
            if ($st) {
                $hasMark = Test-Path -LiteralPath $installedMark
                $setupBase = Get-EnvValue 'APP_URL'; if (-not $setupBase) { $setupBase = 'http://127.0.0.1' }
                if ($st.Users -eq 0 -and $hasMark) {
                    Remove-Item -LiteralPath $installedMark -Force
                    [void] (Invoke-ArtisanSync @('config:clear', '--no-interaction'))
                    Fixed 'CSDL chưa có tài khoản nào nhưng ứng dụng tưởng đã cài (nên đăng nhập luôn báo sai): đã xóa khóa storage\app\installed'
                    $todo = "Mở $($setupBase.TrimEnd('/'))/setup để tạo lại tài khoản quản trị (trang Thiết lập hiện lại)."
                    $bkDir = Join-Path $script:Root 'storage\app\backups'
                    $bks = @(); if (Test-Path -LiteralPath $bkDir) { $bks = @(Get-ChildItem -LiteralPath $bkDir -Filter 'backup_*.zip' -File -ErrorAction SilentlyContinue | Sort-Object Name -Descending) }
                    if ($bks.Count -gt 0) { $todo += "`r`nCó $($bks.Count) bản sao lưu trong storage\app\backups (mới nhất: $($bks[0].Name)). Sau khi đăng nhập: Cài đặt > Sao lưu > Khôi phục để lấy lại dữ liệu cũ." }
                    else { $todo += "`r`nKhông thấy bản sao lưu nào trong storage\app\backups. Nếu có file backup_*.zip ở máy khác/Google Drive: chép vào thư mục đó hoặc tải lên trong Cài đặt > Sao lưu." }
                    Bad 'CSDL đang trống (chưa có tài khoản nào).' $todo
                }
                elseif ($st.Users -gt 0 -and -not $hasMark) {
                    [IO.File]::WriteAllText($installedMark, (Get-Date).ToString('o') + "`r`n")
                    [void] (Invoke-ArtisanSync @('config:clear', '--no-interaction'))
                    Fixed 'CSDL đã có tài khoản nhưng thiếu khóa cài đặt: đã tạo storage\app\installed (không còn bị đẩy sang /setup)'
                }
                elseif ($st.Users -eq 0) { Bad 'CSDL chưa có tài khoản nào.' "Mở $($setupBase.TrimEnd('/'))/setup để tạo tài khoản quản trị." }
                else { Ok "Ứng dụng đã cài, CSDL có $($st.Users) tài khoản" }
            }
        } catch { Warn ('Không kiểm tra được trạng thái cài đặt: ' + $_.Exception.Message) }

        # ---- 8. Web, cổng, HTTPS, tường lửa, migration ----
        Step-Begin 8 9 'Web, HTTPS, tường lửa, cơ sở dữ liệu Laravel' 'cổng web · HTTP/HTTPS · chứng chỉ theo IP · tường lửa · APP_URL · migrate · lịch nền'
        try {
            if ($script:NeedWebRestart) { $script:NeedWebRestart = $false; Stop-Web; [void](Start-Web); Log '  ⚙ Đã khởi động lại web để nhận cấu hình PHP/SSL mới.' 'RoyalBlue' }
            Chk 'cổng web có bị chương trình khác chiếm không'; $ports = @([pscustomobject]@{ P = [int] $state.port; N = 'HTTP' })
            if ($state.https) { $ports += [pscustomobject]@{ P = [int] $state.https_port; N = 'HTTPS' } }
            foreach ($item in $ports) {
                $owner = Get-PortOwner $item.P
                if ($owner -and $owner -notmatch 'frankenphp') { Bad "Cổng $($item.N) $($item.P) đang bị '$owner' chiếm." "Bấm nút 'Giải phóng cổng' (hiện khi web bị xung đột) để tắt Apache/nginx/IIS.`r`nHoặc đổi 'Cổng HTTP' rồi bấm Áp dụng." }
            }
            if (-not (Get-Process frankenphp -ErrorAction SilentlyContinue)) { Warn 'FrankenPHP đang dừng, thử bật ...'; [void](Start-Web) }
            Chk 'web trả lời qua HTTP'; $code = (& curl.exe --noproxy '*' --max-time 8 -sS -o NUL -w '%{http_code}' "http://127.0.0.1:$($state.port)/login" 2>&1 | Out-String).Trim()
            if ($code -in '200', '302') { Ok "Web HTTP trả mã $code" } else { Bad "Web HTTP trả: $code" "Nếu mục [7/9] MySQL còn lỗi thì web chậm/timeout là HỆ QUẢ: sửa MySQL trước (session và cache lưu trong CSDL).`r`nNếu MySQL đã chạy: xem storage\logs\frankenphp-error.log và laravel.log, rồi Bảo trì > Khởi động lại web." }
            if ($state.https) {
                Chk 'web trả lời qua HTTPS'; $code = (& curl.exe --noproxy '*' -k --max-time 8 -sS -o NUL -w '%{http_code}' "https://127.0.0.1:$($state.https_port)/login" 2>&1 | Out-String).Trim()
                if ($code -in '200', '302') { Ok "Web HTTPS trả mã $code" } else { Bad "Web HTTPS trả: $code" "Bấm 'Cập nhật HTTPS' (nút HTTPS) để tạo lại chứng chỉ." }
                Chk 'chứng chỉ HTTPS có khớp IP máy'; $script:ipAt = $null; $now = @(Get-CachedIps); $saved = @($state.https_ips)
                if (@($now | Where-Object { $saved -notcontains $_ }).Count -gt 0) { Bad ('IP máy là ' + ($now -join ', ') + ' nhưng chứng chỉ HTTPS cấp cho ' + ($saved -join ', ') + '.') "Bấm 'Cập nhật HTTPS'.`r`nNên đặt IP tĩnh: QLBH > Cài đặt > Mạng & máy chủ (hoặc đặt DHCP reservation trên router)." }
                else { Ok ('Chứng chỉ HTTPS khớp IP: ' + ($now -join ', ')) }
                if (Test-Path -LiteralPath $script:QlbhRootCaPath) {
                    $caThumb = [Security.Cryptography.X509Certificates.X509Certificate2]::new($script:QlbhRootCaPath).Thumbprint
                    $pubFile = Join-Path $script:Root 'public\certs\rootCA.crt'; $pubThumb = $null
                    if (Test-Path -LiteralPath $pubFile) { try { $pubThumb = [Security.Cryptography.X509Certificates.X509Certificate2]::new($pubFile).Thumbprint } catch { } }
                    if ($pubThumb -eq $caThumb) { Ok 'File chứng chỉ cho điện thoại khớp chứng chỉ đang dùng' }
                    else { [void](Export-QlbhRootCa -ProjectRoot $script:Root); Fixed 'cập nhật public\certs\rootCA.crt - điện thoại cần tải và cài lại chứng chỉ mới' }
                } else { Warn 'Caddy chưa tạo chứng chỉ gốc (chờ web chạy vài giây rồi bấm lại).' }
            } else { Warn "HTTPS chưa bật: camera trên điện thoại sẽ không hoạt động. Bấm nút 'Bật HTTPS'." }
            Chk 'tường lửa'; foreach ($item in $ports) {
                if (Test-QlbhFirewallPort -Port $item.P) { Ok "Tường lửa đã mở cổng $($item.P)" }
                elseif (Ensure-QlbhFirewall -Ports @($item.P)) { Fixed "mở tường lửa cổng $($item.P) cho mạng nội bộ" }
                else { Warn "Tường lửa chưa mở cổng $($item.P) - điện thoại có thể không vào được (cần Administrator)." }
            }
            Chk 'APP_URL'; $ip = @(Get-CachedIps) | Select-Object -First 1
            $appUrl = Get-EnvValue 'APP_URL'
            if ($ip -and (Test-Path -LiteralPath $envPath)) {
                $want = if ([int] $state.port -eq 80) { if ($state.https) { "https://$ip" } else { "http://$ip" } } else { "http://${ip}:$($state.port)" }
                if ($appUrl -eq $want) { Ok "APP_URL đúng ($appUrl)" }
                else {
                    Warn "APP_URL=$appUrl nhưng nên là $want (camera nhận diện khuôn mặt và liên kết sao lưu dùng giá trị này)."
                    if ($script:Sync) { $script:Sync.AppUrlProposal = @{ Old = $appUrl; New = $want } }
                }
            }
            Chk 'kết nối CSDL và migration của Laravel'; $r = Invoke-ArtisanSync @('migrate:status', '--no-interaction')
            if ($r.Code -ne 0 -and $r.Out -match 'Unknown database|\[1049\]') {
                if (Ensure-Database) { Fixed 'tạo database còn thiếu'; $m = Invoke-ArtisanSync @('migrate', '--force', '--no-interaction'); if ($m.Code -eq 0) { Fixed 'chạy migrate tạo bảng' }; $r = Invoke-ArtisanSync @('migrate:status', '--no-interaction') }
            }
            if ($r.Code -ne 0) { Bad 'Laravel không kết nối được CSDL / chạy artisan lỗi:' "Kiểm tra DB_HOST/DB_PORT/DB_DATABASE/DB_USERNAME/DB_PASSWORD trong C:\QLBH\.env.`r`nMySQL phải đang chạy (dòng MySQL màu xanh)."; ($r.Out -split "`r?`n" | Where-Object { $_.Trim() } | Select-Object -First 4) | ForEach-Object { Log "      $_" 'Firebrick' } }
            else { $pending = @($r.Out -split "`r?`n" | Where-Object { $_ -match 'Pending' }).Count; if ($pending) { Warn "Có $pending migration chưa chạy (Bảo trì > Migrate, nên sao lưu trước)." } else { Ok 'CSDL kết nối được, migration đã đầy đủ' } }
            Chk 'lịch nền Laravel'; if (Get-ScheduledTask -TaskName 'QLBH Laravel Scheduler' -ErrorAction SilentlyContinue) {
                $hb = Invoke-ArtisanSync @('scheduler:status', '--no-interaction')
                $txt = [string] (($hb.Out -split "`r?`n" | Where-Object { $_.Trim() } | Select-Object -Last 1))
                if ($txt.Trim() -match '^\d+$' -and [int64] $txt.Trim() -lt 180) { Ok 'Lịch nền Laravel đang chạy (sao lưu tự động, nhắc việc)' } else { Warn "Lịch nền chưa có nhịp tim ($($txt.Trim())). Bấm Bảo trì > Khởi động lại tác vụ nền." }
            } else { Info "Chưa cài lịch nền (sao lưu tự động, nhắc nợ). Bấm Áp dụng ở dòng Cài đặt web để cài." }
            Chk 'hàng đợi (Queue Worker)'; $qm = Get-QueueWorkerMode
            if ($qm.Connection -eq 'database' -and -not $qm.Installed) {
                Bad 'QUEUE_CONNECTION=database nhưng chưa có Queue Worker: file xuất sản phẩm sẽ nằm chờ mãi.' 'Mở Công cụ > Bật / tắt Queue Worker, hoặc đặt QUEUE_CONNECTION=sync trong C:\QLBH\.env.'
            } elseif ($qm.Connection -eq 'database' -and (Get-ScheduledTask -TaskName 'QLBH Queue Worker' -ErrorAction SilentlyContinue).State -ne 'Running') {
                Warn 'Queue Worker đã cài nhưng chưa chạy. Bấm Bảo trì > Khởi động lại tác vụ nền.'
            } elseif ($qm.Connection -eq 'database') { Ok 'Queue Worker đang chạy (xuất file chạy nền)' }
            else { Info 'Hàng đợi đang ở chế độ sync (xuất file chạy ngay trong web). Bật Queue Worker để web nhẹ hơn khi xuất file lớn.' }
            Chk "trợ giúp hệ thống (đổi IP / khởi động lại máy từ trang Cài đặt)"; $hs = Get-HelperStatus
            if ($hs.Ok) { Ok "Trợ giúp 'QLBH Helper' đã cài và đang dùng bản mới nhất" }
            elseif (-not $admin) { Warn "Chưa có trợ giúp hệ thống ($($hs.Reason)). Mở Manager bằng QLBH-Manager.bat (chọn Yes) để tự cài." }
            else {
                Doing "Trợ giúp hệ thống chưa sẵn sàng ($($hs.Reason)), đang tự cài ..."
                if (Ensure-QlbhHelper) { Fixed "cài trợ giúp hệ thống 'QLBH Helper'" } else { Bad "Không cài được trợ giúp 'QLBH Helper'." "Xem dòng đỏ trong Nhật ký. Chạy tay: powershell -ExecutionPolicy Bypass -File C:\QLBH\scripts\install-windows-helper.ps1" }
            }
        } catch { Bad ('Lỗi khi kiểm tra web/CSDL: ' + $_.Exception.Message) }

        # ---- 9. Camera AI + nhật ký lỗi ----
        Step-Begin 9 9 'Camera AI và nhật ký lỗi' 'Camera AI · tác vụ camera cũ · laravel.log 60 phút qua'
        try {
            Chk 'Camera AI'; $cam = Get-CameraInfo
            $desired = Get-CameraDesired
            if (-not $cam.HasFolder) { Info 'Không có thư mục camera-intelligence (bỏ qua).' }
            elseif ($desired -eq $true) {
                if (-not $cam.Complete) {
                    if ($online) {
                        Doing ('Camera AI đang bật trong Cài đặt nhưng thiếu: ' + ($cam.Missing -join ', ') + '. Đang tải và cài (10+ phút lần đầu) ...')
                        $c = Install-CameraPlatform $false
                        $cam = Get-CameraInfo
                        if ($cam.Complete) { Fixed 'cài đủ Camera AI' } else { Bad ('Chưa cài đủ Camera AI, còn thiếu: ' + ($cam.Missing -join ', ')) "Đọc các dòng đỏ ở trên (thường do Python/pip không tải được).`r`nChạy tay: powershell -ExecutionPolicy Bypass -File C:\QLBH\deploy\camera-platform\install-windows.ps1" }
                    } else { Bad ('Camera AI bật trong Cài đặt nhưng thiếu: ' + ($cam.Missing -join ', ')) 'Có Internet rồi bấm lại để tự cài.' }
                }
                if ($cam.Complete) {
                    Ok 'Camera AI đã cài đủ (Python, model, FFmpeg, MediaMTX)'
                    if ($cam.WorkerUp) { Ok 'Camera AI đang chạy (cổng 9070)' }
                    else {
                        Doing 'Cài đặt yêu cầu chạy nhưng chưa chạy, đang bật ...'
                        [void](Invoke-CameraControl 'Start'); Start-Sleep -Seconds 8
                        if (Test-Tcp '127.0.0.1' 9070 800) { Fixed 'bật Camera AI' }
                        else { Bad 'Camera AI chưa lên cổng 9070.' "Vào QLBH > Cài đặt > Camera: kiểm tra địa chỉ RTSP của camera, bấm Lưu.`r`nXem lỗi chi tiết ở camera-intelligence\logs (nếu có) hoặc laravel.log." }
                    }
                }
            }
            elseif ($desired -eq $false) {
                if ($cam.Complete) { Ok 'Camera AI đã cài đủ, hiện TẮT theo Cài đặt (bình thường)' }
                else { Info ('Camera AI chưa cài đủ (thiếu: ' + ($cam.Missing -join ', ') + '). Chỉ cần khi dùng nhận diện khuôn mặt: bật trong Cài đặt rồi bấm lại, hoặc bấm nút Cài Camera AI.') }
            }
            else { Info 'Chưa đọc được Cài đặt camera (database chưa sẵn sàng?). Bỏ qua.' }
            $legacy = Get-ScheduledTask -TaskName 'QLBH Camera Stack' -ErrorAction SilentlyContinue
            if ($legacy) {
                $act = $legacy.Actions | Select-Object -First 1
                $legacyExe = ([string] $act.Execute).Trim('"')
                if ($admin -and $legacyExe -and -not (Test-Path -LiteralPath $legacyExe)) {
                    try { Stop-ScheduledTask -TaskName 'QLBH Camera Stack' -ErrorAction SilentlyContinue; Unregister-ScheduledTask -TaskName 'QLBH Camera Stack' -Confirm:$false -ErrorAction Stop; Fixed "gỡ tác vụ cũ 'QLBH Camera Stack' (chương trình $legacyExe không còn tồn tại)" }
                    catch { Warn ('Không gỡ được tác vụ cũ: ' + $_.Exception.Message) }
                }
                else {
                Warn ("Có tác vụ cũ 'QLBH Camera Stack' (chạy: $($act.Execute) $($act.Arguments)). Bản hiện tại không còn tạo tác vụ này; nó có thể chiếm cổng của MediaMTX (8889/8554). Nếu không dùng Docker cho camera: Bảo trì > Gỡ tác vụ camera cũ.")
                }
            }
        } catch { Bad ('Lỗi khi kiểm tra Camera AI: ' + $_.Exception.Message) }

        try {
            Chk 'laravel.log 60 phút qua'; $groups = @(Get-LogErrors 60)
            if ($groups.Count -eq 0) { Ok 'Không có lỗi mới trong laravel.log (60 phút qua)' }
            foreach ($g in $groups) {
                $title = 'Lỗi khác'; if ($g.Rule) { $title = $g.Rule.Title }
                $line = ('{0} - {1} lần, gần nhất {2}' -f $title, $g.Count, (Format-Age $g.Last))
                $fixed = $false
                if ($g.Rule -and $g.Rule.Auto) {
                    if ($script:FixedIds -contains $g.Id) { $fixed = $true }
                    else { try { $fixed = [bool] (Repair-ByRule $g.Id) } catch { Log ('      Không tự sửa được: ' + $_.Exception.Message) 'DarkOrange' } }
                }
                if ($fixed) { Fixed $line; Set-ErrorIgnored @($g.Id); [void] $script:FixedIds.Add($g.Id) }
                else {
                    $how = 'Xem chi tiết bằng nút "Xem lỗi mới nhất" hoặc "Mở laravel.log".'; if ($g.Rule) { $how = $g.Rule.Hint }
                    Bad $line $how
                    Log ('      ' + $g.Sample) 'Gray'
                }
            }
            if ($script:NeedWebRestart) { $script:NeedWebRestart = $false; Stop-Web; [void](Start-Web); Log '  ⚙ Đã khởi động lại web để nhận cấu hình mới.' 'RoyalBlue' }
        } catch { Bad ('Lỗi khi đọc laravel.log: ' + $_.Exception.Message) }
    } catch { Bad ('Lỗi khi kiểm tra: ' + $_.Exception.Message) }
    finally {
        Step-End
        $script:LogComp = 'general'
        if ($script:Sync) { $script:Sync.Todo = @($script:Todo | ForEach-Object { [string] $_ }); $script:Sync.StepsRunning = $false; $script:Sync.StepsStamp = [guid]::NewGuid().ToString() }
        if ($script:Problems -eq 0) { Log '===== XONG: không còn lỗi nào =====' 'DarkGreen' }
        else {
            Log "===== XONG: còn $($script:Problems) việc cần xử lý =====" 'Firebrick'
            Log 'VIỆC CẦN BẠN LÀM (theo thứ tự):' 'Firebrick'
            $n = 0
            foreach ($t in $script:Todo) { $n++; $first = $true; foreach ($l in ($t -split "`r?`n")) { if ($first) { Log ("  $n. $l") 'Firebrick'; $first = $false } else { Log ("       $l") 'DarkOrange' } } }
        }
        Request-Refresh
    }
}
