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
    $text = $template.Replace('{{SITE_ADDRESSES}}', ($addresses -join ', ')).Replace('{{APP_PUBLIC}}', $publicPath).Replace('{{LOG_FILE}}', $logPath).Replace('{{CADDY_STORAGE}}', $script:QlbhCaddyStorage.Replace('\', '/'))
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
