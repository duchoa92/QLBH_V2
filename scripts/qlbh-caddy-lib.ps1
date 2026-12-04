<#
    Thư viện dùng chung cho QLBH trên Windows (FrankenPHP/Caddy):
    - Tạo Caddyfile: HTTP + HTTPS trong mạng LAN (cần HTTPS để điện thoại dùng được camera)
    - Xuất chứng chỉ gốc để cài lên điện thoại
    - Mở cổng tường lửa cho mạng nội bộ
    Không chạy trực tiếp; được nạp bởi install-windows-frankenphp.ps1 và qlbh-manager-gui.ps1.
#>
$script:QlbhStateFile = 'C:\ProgramData\QLBH\frankenphp\runtime.json'
$script:QlbhCaddyStorage = 'C:\ProgramData\QLBH\caddy'
$script:QlbhRootCaPath = Join-Path $script:QlbhCaddyStorage 'pki\authorities\local\root.crt'

# ---------- Gói offline: thư mục offline\ nằm cạnh scripts\ (đi kèm bộ cài). Luôn dùng trước, chỉ tải Internet khi không có ----------
$script:QlbhOfflineRoot = Join-Path (Split-Path -Parent $PSScriptRoot) 'offline'
function Find-QlbhOfflineFile {
    param([Parameter(Mandatory)] [string] $Filter, [string] $SubDir = '', [long] $MinBytes = 1)
    $dir = $script:QlbhOfflineRoot
    if ($SubDir) { $dir = Join-Path $dir $SubDir }
    if (-not (Test-Path -LiteralPath $dir)) { return $null }
    $f = Get-ChildItem -LiteralPath $dir -Filter $Filter -File -ErrorAction SilentlyContinue |
        Where-Object { $_.Length -ge $MinBytes } | Sort-Object Name -Descending | Select-Object -First 1
    if ($f) { return $f.FullName }
    return $null
}

function Test-QlbhAdmin {
    $p = [Security.Principal.WindowsPrincipal] [Security.Principal.WindowsIdentity]::GetCurrent()
    return $p.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
}

function Get-QlbhState {
    if (Test-Path -LiteralPath $script:QlbhStateFile) {
        try { return (Get-Content -LiteralPath $script:QlbhStateFile -Raw | ConvertFrom-Json) } catch { }
    }
    return $null
}

function Set-QlbhState {
    param([hashtable] $Values)
    $state = Get-QlbhState
    if (-not $state) { return }
    foreach ($key in $Values.Keys) { $state | Add-Member -NotePropertyName $key -NotePropertyValue $Values[$key] -Force }
    [IO.File]::WriteAllText($script:QlbhStateFile, ($state | ConvertTo-Json), [Text.UTF8Encoding]::new($false))
}

# IP LAN của máy chủ (bỏ card ảo, Tailscale, 169.254...). Card có gateway được xếp trước.
function Get-QlbhLanIPv4 {
    $result = @()
    try {
        $configs = @(Get-NetIPConfiguration -ErrorAction Stop | Where-Object {
            $_.IPv4Address -and $_.NetAdapter.Status -eq 'Up' -and $_.InterfaceAlias -notmatch 'vEthernet|VMware|VirtualBox|Loopback|Tailscale|Bluetooth|WSL|Hyper-V|Docker'
        })
        $ordered = @($configs | Where-Object { $_.IPv4DefaultGateway }) + @($configs | Where-Object { -not $_.IPv4DefaultGateway })
        foreach ($config in $ordered) {
            foreach ($address in @($config.IPv4Address)) {
                $ip = [string] $address.IPAddress
                if ($ip -and $ip -notmatch '^(127\.|169\.254\.)' -and $result -notcontains $ip) { $result += $ip }
            }
        }
    } catch { }
    return @($result)
}

# Ghi Caddyfile từ deploy\windows-frankenphp\Caddyfile.template. Trả về thông tin HTTPS để lưu vào runtime.json.
function Write-QlbhCaddyfile {
    param(
        [Parameter(Mandatory)] [string] $ProjectRoot,
        [int] $Port = 8080,
        [bool] $Https = $true,
        [int] $HttpsPort = 0,
        [string] $ConfigRoot = 'C:\ProgramData\QLBH\frankenphp'
    )
    if ($HttpsPort -le 0) { $HttpsPort = if ($Port -eq 80) { 443 } else { 8443 } }
    $ips = @(Get-QlbhLanIPv4)
    $addresses = @("http://:$Port")
    if ($Https) {
        foreach ($name in (@($ips) + @('127.0.0.1', 'localhost'))) { $addresses += ('https://{0}:{1}' -f $name, $HttpsPort) }
    }
    $template = Get-Content -LiteralPath (Join-Path $ProjectRoot 'deploy\windows-frankenphp\Caddyfile.template') -Raw
    $publicPath = (Join-Path $ProjectRoot 'public').Replace('\', '/')
    $logsRoot = Join-Path $ProjectRoot 'storage\logs'
    New-Item -ItemType Directory -Force -Path $ConfigRoot, $logsRoot, $script:QlbhCaddyStorage | Out-Null
    $logPath = (Join-Path $logsRoot 'access.log').Replace('\', '/')
    $caPem = Join-Path (Split-Path $ConfigRoot -Parent) 'frankenphp\cacert.pem'
    if (-not (Test-Path -LiteralPath $caPem)) { $caPem = 'C:\ProgramData\QLBH\frankenphp\cacert.pem' }
    $caIni = ''
    if (Test-Path -LiteralPath $caPem) {
        $caSlash = $caPem.Replace('\', '/')
        $caIni = ('php_ini curl.cainfo "{0}"' -f $caSlash) + "`r`n        " + ('php_ini openssl.cafile "{0}"' -f $caSlash)
    }
    $text = $template.Replace('{{PHP_CA_INI}}', $caIni).Replace('{{SITE_ADDRESSES}}', ($addresses -join ', ')).Replace('{{APP_PUBLIC}}', $publicPath).Replace('{{LOG_FILE}}', $logPath).Replace('{{CADDY_STORAGE}}', $script:QlbhCaddyStorage.Replace('\', '/'))
    [IO.File]::WriteAllText((Join-Path $ConfigRoot 'Caddyfile'), $text, [Text.UTF8Encoding]::new($false))
    return [pscustomobject]@{ enabled = $Https; port = $HttpsPort; ips = @($ips) }
}

# Chép chứng chỉ gốc của Caddy vào public\certs (và tạo lại hồ sơ iPhone). Trả về thumbprint, hoặc $null nếu Caddy chưa tạo chứng chỉ.
function Export-QlbhRootCa {
    param([Parameter(Mandatory)] [string] $ProjectRoot)
    if (-not (Test-Path -LiteralPath $script:QlbhRootCaPath)) { return $null }
    $cert = [Security.Cryptography.X509Certificates.X509Certificate2]::new($script:QlbhRootCaPath)
    $certDir = Join-Path $ProjectRoot 'public\certs'
    New-Item -ItemType Directory -Force -Path $certDir | Out-Null
    $target = Join-Path $certDir 'rootCA.crt'
    if (Test-Path -LiteralPath $target) {
        $old = $null
        try { $old = [Security.Cryptography.X509Certificates.X509Certificate2]::new($target).Thumbprint } catch { }
        if ($old -ne $cert.Thumbprint) {
            $backup = 'C:\ProgramData\QLBH\backup\certs'
            New-Item -ItemType Directory -Force -Path $backup | Out-Null
            Copy-Item -LiteralPath $target -Destination (Join-Path $backup ('rootCA-{0}.crt' -f (Get-Date -Format 'yyyyMMddHHmmss'))) -Force
        }
    }
    Copy-Item -LiteralPath $script:QlbhRootCaPath -Destination $target -Force
    [IO.File]::WriteAllBytes((Join-Path $certDir 'rootCA.cer'), $cert.RawData)
    $profilePath = Join-Path $ProjectRoot 'public\qlbh-lan-ca.mobileconfig'
    if (Test-Path -LiteralPath $profilePath) {
        $xml = [IO.File]::ReadAllText($profilePath)
        $xml = [regex]::Replace($xml, '(?s)<data>.*?</data>', ('<data>' + [Convert]::ToBase64String($cert.RawData) + '</data>'))
        [IO.File]::WriteAllText($profilePath, $xml, [Text.UTF8Encoding]::new($false))
    }
    return $cert.Thumbprint
}

# Cho máy chủ này tin cậy chứng chỉ (để trình duyệt trên chính máy chủ không báo lỗi). Cần Administrator.
function Install-QlbhRootCaLocal {
    if (-not (Test-Path -LiteralPath $script:QlbhRootCaPath)) { return $false }
    & certutil.exe -addstore -f Root $script:QlbhRootCaPath | Out-Null
    return ($LASTEXITCODE -eq 0)
}

# Tác vụ nền chạy web: chạy scripts\run-qlbh-web.ps1 (script này tự ghi lại Caddyfile theo IP hiện tại, đặt PHPRC, đồng bộ APP_URL
# và tự khởi động lại khi đổi mạng hoặc khi FrankenPHP thoát). Cho phép chạy khi dùng pin, không dừng khi rút điện.
function Register-QlbhWebTask {
    param([Parameter(Mandatory)] [string] $ProjectRoot, [string] $TaskName = 'QLBH FrankenPHP')
    $script = Join-Path $ProjectRoot 'scripts\run-qlbh-web.ps1'
    if (-not (Test-Path -LiteralPath $script)) { throw "Không thấy $script" }
    $ps = Join-Path $env:WINDIR 'System32\WindowsPowerShell\v1.0\powershell.exe'
    $action = New-ScheduledTaskAction -Execute $ps -Argument ('-NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden -File "{0}"' -f $script) -WorkingDirectory $ProjectRoot
    $trigger = New-ScheduledTaskTrigger -AtStartup
    $principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
    $settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable `
        -MultipleInstances IgnoreNew -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1)
    Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger $trigger -Principal $principal -Settings $settings -Force | Out-Null
}

function Test-QlbhFirewallPort {
    param([int] $Port)
    $rule = Get-NetFirewallRule -DisplayName "QLBH Web $Port" -ErrorAction SilentlyContinue
    return [bool] ($rule -and $rule.Enabled -eq 'True')
}

# Mở cổng cho mạng nội bộ (mọi profile mạng: Wi-Fi hay bị Windows xếp loại Public). Không mở ra Internet.
function Ensure-QlbhFirewall {
    param([int[]] $Ports)
    if (-not (Test-QlbhAdmin)) { return $false }
    foreach ($port in $Ports) {
        if (-not (Test-QlbhFirewallPort -Port $port)) {
            Get-NetFirewallRule -DisplayName "QLBH Web $port" -ErrorAction SilentlyContinue | Remove-NetFirewallRule -ErrorAction SilentlyContinue
            New-NetFirewallRule -DisplayName "QLBH Web $port" -Direction Inbound -Protocol TCP -LocalPort $port -Action Allow -Profile Any -RemoteAddress LocalSubnet | Out-Null
        }
    }
    return $true
}

# Danh sách extension PHP mà Laravel/QLBH cần. Dùng chung cho trình cài đặt và nút "Kiểm tra & tự sửa lỗi".
$script:QlbhRequiredExtensions = @('curl', 'fileinfo', 'gd', 'intl', 'mbstring', 'openssl', 'pdo_mysql', 'pdo_sqlite', 'zip')

# Ghi (hoặc ghi lại) khối cấu hình extension của QLBH vào php.ini. Tạo php.ini từ php.ini-production nếu chưa có.
function Set-QlbhPhpIniBlock {
    param([Parameter(Mandatory)] [string] $RuntimeBin, [Parameter(Mandatory)] [string] $PhpIni)
    if (-not (Test-Path -LiteralPath $PhpIni)) {
        $template = Join-Path $RuntimeBin 'php.ini-production'
        if (-not (Test-Path -LiteralPath $template)) { throw "Không có php.ini và cũng không có php.ini-production trong $RuntimeBin." }
        Copy-Item -LiteralPath $template -Destination $PhpIni -Force
    }
    $extensionDir = (Join-Path $RuntimeBin 'ext').Replace('\', '/')
    $lines = @('', '; QLBH FrankenPHP runtime extensions (begin)', ('extension_dir="{0}"' -f $extensionDir))
    foreach ($name in $script:QlbhRequiredExtensions) { $lines += ('extension={0}' -f $name) }
    $lines += '; Laravel 12.70 emits PHP 8.6 compatibility deprecations before the request'
    $lines += '; handler is ready. Keep them out of the development error handler.'
    $lines += 'error_reporting=E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED'
    $lines += '; QLBH FrankenPHP runtime extensions (end)'
    $block = ($lines -join "`r`n") + "`r`n"
    $iniText = Get-Content -LiteralPath $PhpIni -Raw
    $iniText = [regex]::Replace($iniText, '(?s)\r?\n; QLBH FrankenPHP runtime extensions.*\z', '')
    [IO.File]::WriteAllText($PhpIni, $iniText + $block, [Text.UTF8Encoding]::new($false))
}

# Trả về danh sách extension còn thiếu (mảng rỗng = đủ). Ném lỗi nếu php.exe không chạy được.
function Get-QlbhMissingExtensions {
    param([Parameter(Mandatory)] [string] $PhpCli, [Parameter(Mandatory)] [string] $PhpIni)
    $modules = (& $PhpCli -c $PhpIni -m 2>&1 | Out-String)
    if ($LASTEXITCODE -ne 0) { throw "PHP đi kèm FrankenPHP không chạy được: $modules" }
    $loaded = @($modules -split "`r?`n" | ForEach-Object { $_.Trim() })
    return @($script:QlbhRequiredExtensions | Where-Object { $_ -notin $loaded })
}

# Cài thư viện PHP (thư mục vendor) bằng Composer chạy trên php.exe của FrankenPHP. Cần Internet.
function Install-QlbhComposerDeps {
    param([Parameter(Mandatory)] [string] $ProjectRoot, [Parameter(Mandatory)] [string] $PhpCli, [Parameter(Mandatory)] [string] $PhpIni)
    # Ưu tiên khôi phục vendor từ gói offline (offline\vendor.zip): không cần Internet, không cần Composer.
    $vendorZip = Find-QlbhOfflineFile 'vendor.zip' -MinBytes 1MB
    if ($vendorZip) {
        try {
            $target = Join-Path $ProjectRoot 'vendor'
            if (Test-Path -LiteralPath $target) { Remove-Item -LiteralPath $target -Recurse -Force -ErrorAction SilentlyContinue }
            $tar = Join-Path $env:WINDIR 'System32\tar.exe'
            if (Test-Path -LiteralPath $tar) {
                & $tar -xf $vendorZip -C $ProjectRoot
                if ($LASTEXITCODE -ne 0) { throw "tar thất bại (mã $LASTEXITCODE)" }
            } else {
                Expand-Archive -LiteralPath $vendorZip -DestinationPath $ProjectRoot -Force
            }
            if (Test-Path -LiteralPath (Join-Path $ProjectRoot 'vendor\autoload.php')) {
                return [pscustomobject]@{ Code = 0; Out = 'Đã khôi phục vendor từ gói offline.'; Ok = $true }
            }
        } catch { Write-Host "Không giải nén được offline\vendor.zip ($($_.Exception.Message)); thử Composer qua Internet." -ForegroundColor Yellow }
    }
    $composerHome = 'C:\ProgramData\QLBH\composer'
    New-Item -ItemType Directory -Force -Path $composerHome | Out-Null
    $phar = Join-Path $composerHome 'composer.phar'
    if (-not (Test-Path -LiteralPath $phar) -or (Get-Item -LiteralPath $phar).Length -lt 1MB) {
        $offlinePhar = Find-QlbhOfflineFile 'composer.phar' -MinBytes 1MB
        if ($offlinePhar) { Copy-Item -LiteralPath $offlinePhar -Destination $phar -Force }
        else {
            [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
            Invoke-WebRequest -Uri 'https://getcomposer.org/download/latest-stable/composer.phar' -OutFile $phar -UseBasicParsing
        }
    }
    $env:COMPOSER_HOME = $composerHome
    $env:COMPOSER_ALLOW_SUPERUSER = '1'
    Push-Location $ProjectRoot
    try {
        $out = & $PhpCli -c $PhpIni $phar install --no-dev --optimize-autoloader --no-interaction --no-progress --ignore-platform-req=php 2>&1 | Out-String
        $code = $LASTEXITCODE
    } finally { Pop-Location }
    return [pscustomobject]@{ Code = $code; Out = $out; Ok = ($code -eq 0 -and (Test-Path -LiteralPath (Join-Path $ProjectRoot 'vendor\autoload.php'))) }
}

# Cài MySQL 8.4 độc lập thành Windows Service QLBHMySQL (cổng 3307, chỉ nghe 127.0.0.1) và tạo database qlbh. Cần Administrator + Internet.
function Install-QlbhMySql {
    param([int] $Port = 3307, [string] $Database = 'qlbh', [string] $Root = 'C:\ProgramData\QLBH\mysql', [string] $Version = '8.4.3')
    $bin = Join-Path $Root 'bin'; $server = Join-Path $bin 'mysqld.exe'; $client = Join-Path $bin 'mysql.exe'
    $data = Join-Path $Root 'data'; $ini = Join-Path $Root 'my.ini'
    if (Get-Service -Name QLBHMySQL -ErrorAction SilentlyContinue) { return 'Service QLBHMySQL đã tồn tại.' }
    if (Test-Path -LiteralPath $data) { throw "Đã có thư mục dữ liệu $data nhưng chưa có service. Không ghi đè để bảo toàn dữ liệu; hãy kiểm tra thủ công." }
    if (-not (Test-Path -LiteralPath $server)) {
        $zip = Join-Path $env:TEMP "mysql-$Version-winx64.zip"; $stage = Join-Path $env:TEMP "mysql-$Version-stage"
        [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
        $offlineZip = Find-QlbhOfflineFile 'mysql-*-winx64.zip' -MinBytes 100MB
        if ($offlineZip) { $zip = $offlineZip }
        elseif (-not (Test-Path -LiteralPath $zip) -or (Get-Item -LiteralPath $zip).Length -lt 100MB) {
            $ok = $false
            foreach ($url in "https://cdn.mysql.com/archives/mysql-8.4/mysql-$Version-winx64.zip", "https://cdn.mysql.com/Downloads/MySQL-8.4/mysql-$Version-winx64.zip") {
                try { Invoke-WebRequest -Uri $url -OutFile $zip -UseBasicParsing; $ok = $true; break } catch { }
            }
            if (-not $ok) { throw "Không tải được MySQL $Version (kiểm tra Internet, hoặc chép thư mục 'offline' từ bộ cài đầy đủ vào thư mục cài QLBH)." }
        }
        if (Test-Path $stage) { Remove-Item -LiteralPath $stage -Recurse -Force }
        Expand-Archive -LiteralPath $zip -DestinationPath $stage -Force
        $inner = Get-ChildItem -LiteralPath $stage -Directory | Select-Object -First 1
        if (-not $inner -or -not (Test-Path (Join-Path $inner.FullName 'bin\mysqld.exe'))) { throw 'Gói MySQL tải về không đúng định dạng.' }
        New-Item -ItemType Directory -Force -Path $Root | Out-Null
        & robocopy.exe $inner.FullName $Root /E /R:2 /W:1 /NFL /NDL /NJH /NJS /NP | Out-Null
        if ($LASTEXITCODE -ge 8) { throw "Chép MySQL thất bại (robocopy mã $LASTEXITCODE)." }
        Remove-Item -LiteralPath $stage -Recurse -Force -ErrorAction SilentlyContinue
    }
    $cfg = @"
[client]
port=$Port

[mysqld]
basedir=$($Root.Replace('\', '/'))
datadir=$($data.Replace('\', '/'))
port=$Port
bind-address=127.0.0.1
mysqlx=0
log-error=$((Join-Path $Root 'mysqld.log').Replace('\', '/'))
pid-file=$((Join-Path $Root 'mysqld.pid').Replace('\', '/'))
explicit_defaults_for_timestamp=1
character-set-server=utf8mb4
"@
    [IO.File]::WriteAllText($ini, $cfg, [Text.UTF8Encoding]::new($false))
    & $server "--defaults-file=$ini" --initialize-insecure
    if ($LASTEXITCODE -ne 0) { throw "Khởi tạo dữ liệu MySQL thất bại (mã $LASTEXITCODE). Nếu thiếu VCRUNTIME/MSVCP, cài Microsoft Visual C++ Redistributable x64 rồi thử lại." }
    & $server --install QLBHMySQL "--defaults-file=$ini"
    if ($LASTEXITCODE -ne 0) { throw "Không đăng ký được service QLBHMySQL (mã $LASTEXITCODE)." }
    Set-Service -Name QLBHMySQL -StartupType Automatic
    Start-Service -Name QLBHMySQL
    for ($i = 0; $i -lt 40; $i++) { if (Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue) { break }; Start-Sleep -Seconds 1 }
    if (-not (Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue)) { throw "MySQL không mở cổng $Port (xem $Root\mysqld.log)." }
    & $client --no-defaults --protocol=TCP --host=127.0.0.1 --port=$Port --user=root -e "CREATE DATABASE IF NOT EXISTS ``$Database`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    if ($LASTEXITCODE -ne 0) { throw 'Không tạo được database qlbh.' }
    return "Đã cài MySQL $Version (service QLBHMySQL, cổng $Port) và tạo database $Database."
}

# PHP trên Windows không có sẵn chứng chỉ gốc nên gọi HTTPS ra ngoài (VietQR, ...) báo cURL error 60. Tải cacert.pem và khai báo trong php.ini.
# Trả về $true nếu php.ini vừa được thay đổi (cần khởi động lại web).
function Ensure-QlbhCaBundle {
    param([Parameter(Mandatory)] [string] $PhpIni)
    $pem = 'C:\ProgramData\QLBH\frankenphp\cacert.pem'
    New-Item -ItemType Directory -Force -Path (Split-Path $pem -Parent) | Out-Null
    if (-not (Test-Path -LiteralPath $pem) -or (Get-Item -LiteralPath $pem).Length -lt 100KB) {
        $offlinePem = Find-QlbhOfflineFile 'cacert.pem' -MinBytes 100KB
        if ($offlinePem) { Copy-Item -LiteralPath $offlinePem -Destination $pem -Force }
        else {
            [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
            Invoke-WebRequest -Uri 'https://curl.se/ca/cacert.pem' -OutFile $pem -UseBasicParsing
        }
    }
    $path = $pem.Replace('\', '/')
    $text = [IO.File]::ReadAllText($PhpIni)
    $want = "; QLBH CA bundle (begin)`r`ncurl.cainfo=`"$path`"`r`nopenssl.cafile=`"$path`"`r`n; QLBH CA bundle (end)"
    if ($text.Contains($want)) { return $false }
    $text = [regex]::Replace($text, '(?s)\r?\n; QLBH CA bundle \(begin\).*?; QLBH CA bundle \(end\)', '')
    [IO.File]::WriteAllText($PhpIni, $text.TrimEnd() + "`r`n`r`n" + $want + "`r`n", [Text.UTF8Encoding]::new($false))
    return $true
}
