<#
    Tự tải và cài các thành phần còn thiếu cho QLBH Manager (không có giao diện).
    Được nạp bởi qlbh-manager-core.ps1. Cần $script:Root; các hàm Log, Test-Tcp, Get-EnvValue do core cung cấp.
#>
$script:ManagerStateFile = 'C:\ProgramData\QLBH\manager.json'

# ---------- trạng thái nhỏ của Manager (vd. "đã sửa lỗi X lúc nào" để không báo lại lỗi cũ) ----------
function Get-ManagerState {
    if (Test-Path -LiteralPath $script:ManagerStateFile) {
        try { return (Get-Content -LiteralPath $script:ManagerStateFile -Raw | ConvertFrom-Json) } catch { }
    }
    return [pscustomobject]@{}
}
function Set-ManagerState([string] $Key, $Value) {
    $s = Get-ManagerState
    $s | Add-Member -NotePropertyName $Key -NotePropertyValue $Value -Force
    New-Item -ItemType Directory -Force -Path (Split-Path $script:ManagerStateFile -Parent) | Out-Null
    [IO.File]::WriteAllText($script:ManagerStateFile, ($s | ConvertTo-Json -Depth 5), [Text.UTF8Encoding]::new($false))
}

# ---------- kiểm tra môi trường ----------
function Test-Internet {
    foreach ($h in 'github.com', 'getcomposer.org', 'pypi.org') { if (Test-Tcp $h 443 2500) { return $true } }
    return $false
}
# Gói cài offline (thư mục offline\ đi kèm bộ cài): đủ FrankenPHP + MySQL là cài được web và database không cần mạng.
function Test-OfflineBundle {
    return [bool]((Find-QlbhOfflineFile 'frankenphp-*.zip' -MinBytes 20MB) -and (Find-QlbhOfflineFile 'mysql-*-winx64.zip' -MinBytes 100MB))
}
# Có Internet HOẶC có gói offline: các bước tự cài dùng điều kiện này thay cho Test-Internet.
function Test-CanInstall { return ((Test-OfflineBundle) -or (Test-Internet)) }
# Camera AI cần thêm gói offline\camera (thư viện Python, FFmpeg, MediaMTX) hoặc Internet.
function Test-CanInstallCamera {
    return ((Test-Path -LiteralPath (Join-Path $script:Root 'offline\camera\wheels')) -or (Test-Internet))
}
function Get-FreeGB {
    try { return [Math]::Round(([IO.DriveInfo]::new([IO.Path]::GetPathRoot($script:Root))).AvailableFreeSpace / 1GB, 1) } catch { return 999 }
}
function Test-VcRuntime {
    return ((Test-Path -LiteralPath "$env:WINDIR\System32\vcruntime140.dll") -and (Test-Path -LiteralPath "$env:WINDIR\System32\msvcp140.dll"))
}
function Update-ProcessPath {
    $env:PATH = [Environment]::GetEnvironmentVariable('PATH', 'Machine') + ';' + [Environment]::GetEnvironmentVariable('PATH', 'User')
}

# ---------- tải file / chạy lệnh có ghi log ----------
function Get-QlbhDownload([string] $Url, [string] $OutFile) {
    $ProgressPreference = 'SilentlyContinue'
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    $last = $null
    for ($i = 1; $i -le 3; $i++) {
        try { Invoke-WebRequest -Uri $Url -OutFile $OutFile -UseBasicParsing; return } catch { $last = $_; Start-Sleep -Seconds 2 }
    }
    throw "Không tải được $Url ($($last.Exception.Message))"
}

# Chạy một chương trình, mỗi dòng in ra được ghi vào khung nhật ký. Trả về mã thoát và vài dòng cuối.
function Invoke-NativeLogged([string] $Exe, [string[]] $ArgList = @(), [bool] $ShowAll = $false) {
    $ErrorActionPreference = 'Continue'
    $tail = New-Object System.Collections.ArrayList
    & $Exe @ArgList 2>&1 | ForEach-Object {
        $t = ([string] $_).TrimEnd()
        if ($t) {
            [void] $tail.Add($t); if ($tail.Count -gt 12) { $tail.RemoveAt(0) }
            if ($ShowAll) { Log ('      ' + $t) 'Gray' }
        }
    }
    $code = $LASTEXITCODE
    return [pscustomobject]@{ Code = $code; Tail = @($tail) }
}

# Chạy một script .ps1 con (vd. trình cài đặt) và đưa toàn bộ chữ nó in ra vào khung nhật ký.
function Invoke-ScriptLogged([string] $Path, [string[]] $ArgList = @()) {
    if (-not (Test-Path -LiteralPath $Path)) { Log "      Thiếu file $Path" 'Firebrick'; return 1 }
    $ErrorActionPreference = 'Continue'
    try { [Console]::OutputEncoding = [Text.Encoding]::UTF8 } catch { }
    $all = @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $Path) + $ArgList
    & powershell.exe @all 2>&1 | ForEach-Object {
        $t = ([string] $_).TrimEnd()
        if ($t) { $c = 'Gray'; if ($_ -is [System.Management.Automation.ErrorRecord]) { $c = 'Firebrick' }; Log ('      ' + $t) $c }
    }
    return $LASTEXITCODE
}

# ---------- Microsoft Visual C++ Runtime (MySQL, FrankenPHP, Python cần) ----------
function Install-VcRuntime {
    $exe = Find-QlbhOfflineFile 'vc_redist.x64.exe' -MinBytes 5MB
    if (-not $exe) {
        $exe = Join-Path $env:TEMP 'vc_redist.x64.exe'
        Get-QlbhDownload 'https://aka.ms/vs/17/release/vc_redist.x64.exe' $exe
    }
    $p = Start-Process -FilePath $exe -ArgumentList '/install', '/quiet', '/norestart' -Wait -PassThru
    if ($p.ExitCode -notin 0, 1638, 3010) { throw "Cài Visual C++ Runtime thất bại (mã $($p.ExitCode))." }
    return ($p.ExitCode -eq 3010)
}

# ---------- Node.js + build giao diện (public\build) ----------
function Find-NodeExe {
    $c = Get-Command node.exe -ErrorAction SilentlyContinue
    if ($c) { return $c.Source }
    $p = Join-Path $env:ProgramFiles 'nodejs\node.exe'
    if (Test-Path -LiteralPath $p) { return $p }
    return $null
}
function Test-NodeVersionOk([string] $NodeExe) {
    try {
        $v = (& $NodeExe -v 2>$null | Out-String).Trim()
        if ($v -match '^v(\d+)\.(\d+)') {
            $major = [int] $Matches[1]; $minor = [int] $Matches[2]
            return ($major -ge 23 -or ($major -eq 22 -and $minor -ge 12) -or ($major -eq 20 -and $minor -ge 19))
        }
    } catch { }
    return $false
}
function Install-Node {
    $winget = Get-Command winget.exe -ErrorAction SilentlyContinue
    if ($winget) {
        Log '      Cài Node.js LTS bằng winget ...' 'Gray'
        [void](Invoke-NativeLogged $winget.Source @('install', '--id', 'OpenJS.NodeJS.LTS', '-e', '--silent', '--accept-package-agreements', '--accept-source-agreements'))
        Update-ProcessPath
        $n = Find-NodeExe
        if ($n -and (Test-NodeVersionOk $n)) { return }
    }
    Log '      Tải bộ cài Node.js 22 LTS từ nodejs.org ...' 'Gray'
    $ProgressPreference = 'SilentlyContinue'
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    $base = 'https://nodejs.org/dist/latest-v22.x/'
    $sums = [string] (Invoke-WebRequest -Uri ($base + 'SHASUMS256.txt') -UseBasicParsing).Content
    $m = [regex]::Match($sums, 'node-v[\d\.]+-x64\.msi')
    if (-not $m.Success) { throw 'Không tìm thấy bộ cài Node.js trên nodejs.org.' }
    $msi = Join-Path $env:TEMP $m.Value
    Get-QlbhDownload ($base + $m.Value) $msi
    $p = Start-Process -FilePath 'msiexec.exe' -ArgumentList '/i', ('"{0}"' -f $msi), '/qn', '/norestart' -Wait -PassThru
    if ($p.ExitCode -notin 0, 3010) { throw "Cài Node.js thất bại (mã $($p.ExitCode))." }
    Update-ProcessPath
}
# Cài Node (nếu thiếu/cũ), npm ci, npm run build, chép model nhận diện khuôn mặt cho trình duyệt. Cần Internet.
function Invoke-FrontendBuild {
    $node = Find-NodeExe
    if (-not $node -or -not (Test-NodeVersionOk $node)) { Install-Node; $node = Find-NodeExe }
    if (-not $node) { throw 'Không cài được Node.js. Cài tay từ https://nodejs.org (bản LTS) rồi bấm lại.' }
    $nodeDir = Split-Path $node -Parent
    $env:PATH = "$nodeDir;$env:PATH"
    $npm = Join-Path $nodeDir 'npm.cmd'
    Remove-Item Env:NODE_ENV -ErrorAction SilentlyContinue
    Push-Location $script:Root
    try {
        $mode = 'install'; if (Test-Path -LiteralPath (Join-Path $script:Root 'package-lock.json')) { $mode = 'ci' }
        Log "      npm $mode (tải thư viện giao diện, vài phút) ..." 'Gray'
        $r = Invoke-NativeLogged $npm @($mode, '--no-audit', '--no-fund')
        if ($r.Code -ne 0) { throw ("npm $mode thất bại: " + ($r.Tail -join ' | ')) }
        Log '      npm run build ...' 'Gray'
        $r = Invoke-NativeLogged $npm @('run', 'build')
        if ($r.Code -ne 0) { throw ('npm run build thất bại: ' + ($r.Tail -join ' | ')) }
        if (-not (Test-Path -LiteralPath (Join-Path $script:Root 'public\models\human\faceres.json'))) {
            $r = Invoke-NativeLogged $node @('scripts/copy-face-models.mjs')
            if ($r.Code -ne 0) { Log ('      Không chép được model khuôn mặt cho trình duyệt: ' + ($r.Tail -join ' | ')) 'DarkOrange' }
        }
    } finally { Pop-Location }
    return (Test-Path -LiteralPath (Join-Path $script:Root 'public\build\manifest.json'))
}

# ---------- thư viện PHP (composer) ----------
function Invoke-ComposerInstall {
    $state = Get-QlbhState
    if (-not $state) { throw 'Chưa cấu hình FrankenPHP.' }
    if (-not (Test-Path -LiteralPath $state.php_cli)) { throw 'Thiếu php.exe của FrankenPHP nên chưa chạy composer được. Bấm nút "Cài web" (hoặc Kiểm tra & tự sửa lỗi) để tải lại runtime trước.' }
    $c = Install-QlbhComposerDeps -ProjectRoot $script:Root -PhpCli $state.php_cli -PhpIni $state.php_ini
    if (-not $c.Ok) { throw ('composer install thất bại: ' + (($c.Out -split "`r?`n" | Where-Object { $_.Trim() } | Select-Object -Last 4) -join ' | ')) }
    return $true
}

# ---------- cURL error 60 (PHP không tin chứng chỉ HTTPS bên ngoài, vd. VietQR) ----------
# Trả về $true nếu đã thay đổi gì đó (cần khởi động lại web).
function Repair-Ssl {
    $state = Get-QlbhState
    if (-not $state) { return $false }
    $changed = [bool] (Ensure-QlbhCaBundle -PhpIni $state.php_ini)
    $needCaddy = $true
    if (Test-Path -LiteralPath $state.caddyfile) { $needCaddy = ((Get-Content -LiteralPath $state.caddyfile -Raw) -notmatch 'curl\.cainfo') }
    if ($needCaddy) {
        $httpsOn = [bool] $state.https
        $httpsPort = 0; if ($httpsOn) { $httpsPort = [int] $state.https_port }
        $h = Write-QlbhCaddyfile -ProjectRoot $script:Root -Port ([int] $state.port) -Https $httpsOn -HttpsPort $httpsPort -ConfigRoot (Split-Path $state.caddyfile -Parent)
        if ($httpsOn) { Set-QlbhState @{ https_ips = @($h.ips) } }
        $changed = $true
    }
    return $changed
}
# Thử gọi HTTPS ra ngoài bằng đúng php.exe + php.ini của QLBH. Trả về: ok | ssl | network | error
function Test-PhpSsl {
    $state = Get-QlbhState
    if (-not $state -or -not (Test-Path -LiteralPath $state.php_cli)) { return [pscustomobject]@{ Result = 'error'; Detail = 'chưa có PHP' } }
    $probe = Join-Path $env:TEMP 'qlbh-ssl-probe.php'
    $php = @'
<?php
$c = curl_init('https://api.vietqr.io/v2/banks');
curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => true, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 8]);
curl_exec($c);
echo curl_errno($c), '|', curl_error($c), '|', (string) ini_get('curl.cainfo');
'@
    [IO.File]::WriteAllText($probe, $php, [Text.UTF8Encoding]::new($false))
    $out = (& $state.php_cli -c $state.php_ini $probe 2>&1 | Out-String).Trim()
    Remove-Item -LiteralPath $probe -Force -ErrorAction SilentlyContinue
    $parts = $out -split '\|'
    $errno = 0; [void][int]::TryParse($parts[0], [ref] $errno)
    if ($parts[0] -eq '0') { return [pscustomobject]@{ Result = 'ok'; Detail = '' } }
    if ($errno -in 35, 51, 58, 59, 60, 77) { return [pscustomobject]@{ Result = 'ssl'; Detail = $out } }
    if ($errno -in 5, 6, 7, 28) { return [pscustomobject]@{ Result = 'network'; Detail = $out } }
    return [pscustomobject]@{ Result = 'error'; Detail = $out }
}

# ---------- MySQL: tạo database nếu chưa có ----------
function Ensure-Database {
    $mysql = 'C:\ProgramData\QLBH\mysql\bin\mysql.exe'
    if (-not (Test-Path -LiteralPath $mysql)) { return $false }
    $port = Get-EnvValue 'DB_PORT'; if (-not $port) { $port = '3307' }
    $db = Get-EnvValue 'DB_DATABASE'; if (-not $db) { $db = 'qlbh' }
    $user = Get-EnvValue 'DB_USERNAME'; if (-not $user) { $user = 'root' }
    $pass = Get-EnvValue 'DB_PASSWORD'
    $a = @('--no-defaults', '--protocol=TCP', '--host=127.0.0.1', "--port=$port", "--user=$user")
    if ($pass) { $a += "--password=$pass" }
    $a += '-e'; $a += ('CREATE DATABASE IF NOT EXISTS `{0}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;' -f $db)
    $r = Invoke-NativeLogged $mysql $a
    return ($r.Code -eq 0)
}

# ---------- quyền ghi storage ----------
function Repair-StoragePerms {
    foreach ($rel in 'storage', 'bootstrap\cache') {
        $dir = Join-Path $script:Root $rel
        if (Test-Path -LiteralPath $dir) { & icacls.exe $dir /grant '*S-1-5-32-545:(OI)(CI)M' /T /C /Q 2>&1 | Out-Null }
    }
    return $true
}

# ---------- Camera AI ----------
function Get-CameraInfo {
    $deploy = Join-Path $script:Root 'deploy\camera-platform'
    $ai = Join-Path $script:Root 'camera-intelligence'
    $info = [ordered]@{}
    $info.HasFolder = (Test-Path -LiteralPath $ai)
    $info.HasVenv = (Test-Path -LiteralPath (Join-Path $ai '.venv\Scripts\python.exe'))
    $info.HasMediaMtx = (Test-Path -LiteralPath (Join-Path $deploy 'runtime\mediamtx.exe'))
    $ff = $null
    $ffRoot = Join-Path $deploy 'runtime\ffmpeg'
    if (Test-Path -LiteralPath $ffRoot) { $ff = Get-ChildItem -Path $ffRoot -Filter 'ffmpeg.exe' -File -Recurse -ErrorAction SilentlyContinue | Select-Object -First 1 }
    $info.HasFfmpeg = [bool] ($ff -or (Get-Command ffmpeg.exe -ErrorAction SilentlyContinue))
    $info.HasModels = ((Test-Path -LiteralPath (Join-Path $ai 'models\face_detection_yunet_2023mar.onnx')) -and (Test-Path -LiteralPath (Join-Path $ai 'models\face_recognition_sface_2021dec.onnx')))
    $info.HasConfig = (Test-Path -LiteralPath (Join-Path $ai 'config.yaml'))
    $missing = @()
    if (-not $info.HasVenv) { $missing += 'Python + thư viện AI' }
    if (-not $info.HasModels) { $missing += 'model khuôn mặt' }
    if (-not $info.HasFfmpeg) { $missing += 'FFmpeg' }
    if (-not $info.HasMediaMtx) { $missing += 'MediaMTX' }
    $info.Missing = $missing
    $info.Complete = ($missing.Count -eq 0)
    $info.WorkerUp = (Test-Tcp '127.0.0.1' 9070 300)
    $task = Get-ScheduledTask -TaskName 'QLBH Camera Intelligence' -ErrorAction SilentlyContinue
    $info.TaskState = if ($task) { [string] $task.State } else { '' }
    return [pscustomobject] $info
}
# $true = Cài đặt QLBH yêu cầu chạy nhận diện, $false = yêu cầu tắt, $null = không xác định (vd. database chưa lên).
function Get-CameraDesired {
    $state = Get-QlbhState
    if (-not $state -or -not (Test-Path -LiteralPath (Join-Path $script:Root 'vendor\autoload.php'))) { return $null }
    $r = Invoke-ArtisanSync @('camera-platform:sync', '--check', '--no-interaction')
    if ($r.Code -eq 0) { return $true }
    if ($r.Code -eq 10) { return $false }
    return $null
}
function Install-CameraPlatform([bool] $Standby) {
    $script = Join-Path $script:Root 'deploy\camera-platform\install-windows.ps1'
    $a = @(); if ($Standby) { $a += '-Standby' }
    return (Invoke-ScriptLogged $script $a)
}
function Invoke-CameraControl([string] $Action) {
    $script = Join-Path $script:Root 'deploy\camera-platform\control-windows.ps1'
    $code = Invoke-ScriptLogged $script @('-Action', $Action)
    if ($code -eq 2) { Log 'Camera AI chưa được cài. Bấm nút "Cài Camera AI".' 'Firebrick' }
    elseif ($code -eq 3) { Log 'Chưa có camera-intelligence\config.yaml. Vào QLBH > Cài đặt > Camera: bật nhận diện, thêm camera RTSP rồi bấm Lưu.' 'DarkOrange' }
    return $code
}

# ---------- MySQL: chẩn đoán từng bước, phân loại (thư viện / cấu hình / dữ liệu / cổng) và sửa ----------
function Get-MySqlPaths {
    $r = 'C:\ProgramData\QLBH\mysql'
    return [pscustomobject]@{
        Root = $r; Server = (Join-Path $r 'bin\mysqld.exe'); Client = (Join-Path $r 'bin\mysql.exe'); Admin = (Join-Path $r 'bin\mysqladmin.exe')
        Data = (Join-Path $r 'data'); Ini = (Join-Path $r 'my.ini'); Log = (Join-Path $r 'mysqld.log'); Pid = (Join-Path $r 'mysqld.pid')
    }
}
function Get-MySqlIniText([int] $Port) {
    $p = Get-MySqlPaths
    $lines = @(
        '[client]', "port=$Port", '',
        '[mysqld]',
        ('basedir=' + $p.Root.Replace('\', '/')),
        ('datadir=' + $p.Data.Replace('\', '/')),
        "port=$Port",
        'bind-address=127.0.0.1',
        'mysqlx=0',
        ('log-error=' + $p.Log.Replace('\', '/')),
        ('pid-file=' + $p.Pid.Replace('\', '/')),
        'explicit_defaults_for_timestamp=1',
        'character-set-server=utf8mb4'
    )
    return (($lines -join "`r`n") + "`r`n")
}
# Tải và chép lại chương trình MySQL (bin, lib, share). Không đụng tới thư mục data và my.ini.
function Install-MySqlFiles([string] $Version = '8.4.3') {
    $p = Get-MySqlPaths
    $zip = Join-Path $env:TEMP "mysql-$Version-winx64.zip"; $stage = Join-Path $env:TEMP "mysql-$Version-stage"
    $offlineZip = Find-QlbhOfflineFile 'mysql-*-winx64.zip' -MinBytes 100MB
    if ($offlineZip) { $zip = $offlineZip }
    elseif (-not (Test-Path -LiteralPath $zip) -or (Get-Item -LiteralPath $zip).Length -lt 100MB) {
        Remove-Item -LiteralPath $zip -Force -ErrorAction SilentlyContinue
        $ok = $false
        foreach ($url in "https://cdn.mysql.com/archives/mysql-8.4/mysql-$Version-winx64.zip", "https://cdn.mysql.com/Downloads/MySQL-8.4/mysql-$Version-winx64.zip") {
            try { Get-QlbhDownload $url $zip; $ok = $true; break } catch { }
        }
        if (-not $ok) { throw "Không tải được MySQL $Version (kiểm tra Internet)." }
    }
    if (Test-Path -LiteralPath $stage) { Remove-Item -LiteralPath $stage -Recurse -Force }
    Expand-Archive -LiteralPath $zip -DestinationPath $stage -Force
    $inner = Get-ChildItem -LiteralPath $stage -Directory | Select-Object -First 1
    if (-not $inner -or -not (Test-Path -LiteralPath (Join-Path $inner.FullName 'bin\mysqld.exe'))) {
        if (-not $offlineZip) { Remove-Item -LiteralPath $zip -Force -ErrorAction SilentlyContinue }
        throw 'Gói MySQL tải về bị hỏng hoặc sai định dạng (đã xóa, bấm lại để tải lại).'
    }
    New-Item -ItemType Directory -Force -Path $p.Root | Out-Null
    & robocopy.exe $inner.FullName $p.Root /E /R:2 /W:1 /NFL /NDL /NJH /NJS /NP | Out-Null
    if ($LASTEXITCODE -ge 8) { throw "Chép MySQL thất bại (robocopy mã $LASTEXITCODE)." }
    Remove-Item -LiteralPath $stage -Recurse -Force -ErrorAction SilentlyContinue
}
# Chạy mysqld ở chế độ console vài giây để thấy lỗi thật (khi service không ghi được log).
function Test-MySqlConsoleStart([int] $Port, [int] $WaitSec = 20) {
    $p = Get-MySqlPaths
    $out = Join-Path $env:TEMP 'qlbh-mysqld-probe.txt'
    Remove-Item -LiteralPath $out, "$out.o" -Force -ErrorAction SilentlyContinue
    $proc = Start-Process -FilePath $p.Server -ArgumentList @("--defaults-file=$($p.Ini)", '--console') -RedirectStandardError $out -RedirectStandardOutput "$out.o" -WindowStyle Hidden -PassThru
    $up = $false
    for ($i = 0; $i -lt ($WaitSec * 2); $i++) {
        Start-Sleep -Milliseconds 500
        if ($proc.HasExited) { break }
        if (Test-Tcp '127.0.0.1' $Port 300) { $up = $true; break }
    }
    if (-not $proc.HasExited) {
        if ($up -and (Test-Path -LiteralPath $p.Admin)) { try { & $p.Admin --no-defaults --protocol=TCP --host=127.0.0.1 --port=$Port --user=root shutdown 2>&1 | Out-Null; [void] $proc.WaitForExit(20000) } catch { } }
        if (-not $proc.HasExited) { Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue; Start-Sleep -Seconds 1 }
    }
    $exit = $null; if ($proc.HasExited) { $exit = $proc.ExitCode }
    $text = ''
    foreach ($f in $out, "$out.o") { if (Test-Path -LiteralPath $f) { $text += [string] (Get-Content -LiteralPath $f -Raw -ErrorAction SilentlyContinue) } }
    return [pscustomobject]@{ Up = $up; ExitCode = $exit; Text = $text }
}
function Get-TextTail([string] $Text, [int] $Lines = 12) {
    return ((($Text -split "`r?`n") | Where-Object { $_.Trim() } | Select-Object -Last $Lines) -join "`r`n")
}
# Trả về: Ok, Kind (library | config | data | port | unknown), Message, How, Output, Fixes, Port, NeedMigrate, PortChanged.
function Repair-MySql {
    param([int] $Port = 3307, [bool] $Online = $true)
    $ErrorActionPreference = 'Continue'
    $p = Get-MySqlPaths
    $fixes = New-Object System.Collections.ArrayList
    $startPort = $Port; $reinit = $false; $reinstalled = $false
    $note = { param([string] $t) [void] $fixes.Add($t); Log "      ⚙ Đã tự sửa: $t" 'RoyalBlue' }
    $result = { param([bool] $ok, [string] $kind, [string] $msg, [string] $how, [string] $out)
        [pscustomobject]@{ Ok = $ok; Kind = $kind; Message = $msg; How = $how; Output = $out; Fixes = @($fixes); Port = $Port; NeedMigrate = $reinit; PortChanged = ($Port -ne $startPort) } }
    $reinstallHow = "CÀI LẠI MYSQL (giữ nguyên dữ liệu): nối Internet rồi bấm 'Kiểm tra & tự sửa lỗi' hoặc Bảo trì > Sửa / cài lại MySQL.`r`nDữ liệu nằm ở $($p.Data) và không bị xóa."

    # [1] Visual C++ và file chương trình (lỗi do thư viện / bộ cài)
    Log '      [1/6] Kiểm tra Visual C++ và file chương trình MySQL ...' 'Gray'
    if (-not (Test-VcRuntime)) {
        if (-not $Online) { return (& $result $false 'library' 'Thiếu Microsoft Visual C++ Runtime nên MySQL không chạy được (lỗi thư viện hệ thống).' "CÀI LẠI: nối Internet rồi bấm lại (tự cài), hoặc tải và chạy https://aka.ms/vs/17/release/vc_redist.x64.exe rồi khởi động lại máy." '') }
        [void] (Install-VcRuntime); & $note 'cài Microsoft Visual C++ Runtime (x64)'
    }
    $broken = (-not (Test-Path -LiteralPath $p.Server)) -or (-not (Test-Path -LiteralPath $p.Client))
    if (-not $broken -and (Get-Item -LiteralPath $p.Server).Length -lt 1MB) { $broken = $true }
    if (-not $broken) {
        $ver = ''; $vc = 1
        try { $ver = (& $p.Server --version 2>&1 | Out-String).Trim(); $vc = $LASTEXITCODE } catch { $ver = $_.Exception.Message }
        if ($vc -ne 0 -or $ver -notmatch 'mysqld') { $broken = $true; Log "      mysqld.exe --version lỗi (mã $vc): $ver" 'DarkOrange' } else { Log "      $ver" 'Gray' }
    }
    if ($broken) {
        if (-not $Online) { return (& $result $false 'library' 'File chương trình MySQL bị thiếu hoặc hỏng (lỗi bộ cài / thư viện).' $reinstallHow '') }
        Log '      File MySQL thiếu/hỏng, đang tải và cài lại chương trình (vài phút) ...' 'RoyalBlue'
        Stop-Service QLBHMySQL -Force -ErrorAction SilentlyContinue
        Get-Process mysqld -ErrorAction SilentlyContinue | Where-Object { $_.Path -like "$($p.Root)*" } | Stop-Process -Force -ErrorAction SilentlyContinue
        Install-MySqlFiles; $reinstalled = $true; & $note 'cài lại chương trình MySQL 8.4 (giữ nguyên dữ liệu)'
    }

    # [2] Cổng
    Log "      [2/6] Kiểm tra cổng $Port ..." 'Gray'
    $owner = Get-PortOwner $Port
    if ($owner) {
        $mine = $null
        if ($owner -match '^mysqld') { try { $mine = Get-CimInstance Win32_Process -Filter "Name='mysqld.exe'" | Where-Object { $_.ExecutablePath -like "$($p.Root)*" } | Select-Object -First 1 } catch { } }
        if ($mine) { Stop-Process -Id $mine.ProcessId -Force -ErrorAction SilentlyContinue; Start-Sleep -Seconds 2; & $note 'tắt tiến trình mysqld của QLBH đang treo giữ cổng' }
        elseif ($owner -match '^mysqld') {
            return (& $result $false 'port' "Cổng $Port đang có một MySQL khác (không phải của QLBH) chạy." "Nếu đó là MySQL cũ (vd. Laragon) bạn muốn tiếp tục dùng: sửa DB_USERNAME/DB_PASSWORD trong C:\QLBH\.env cho khớp với nó.`r`nNếu muốn dùng MySQL của QLBH: tắt MySQL kia rồi bấm lại." '')
        }
        else {
            $new = $null
            foreach ($c in (($Port + 1)..($Port + 20))) { if (-not (Get-PortOwner $c)) { $new = $c; break } }
            if (-not $new) { return (& $result $false 'port' "Cổng $Port đang bị '$owner' chiếm và không tìm được cổng trống thay thế." "Tắt chương trình '$owner' (Task Manager) rồi bấm lại." '') }
            Set-EnvValue 'DB_PORT' ([string] $new); $Port = $new
            & $note "đổi cổng MySQL sang $new vì cổng $startPort đang bị '$owner' chiếm (đã cập nhật DB_PORT trong .env)"
        }
    }

    # [3] my.ini (lỗi cấu hình: sửa luôn)
    Log '      [3/6] Kiểm tra my.ini ...' 'Gray'
    $want = Get-MySqlIniText $Port
    $have = ''; if (Test-Path -LiteralPath $p.Ini) { $have = [IO.File]::ReadAllText($p.Ini) }
    if ((($have -replace "`r`n", "`n").Trim()) -ne (($want -replace "`r`n", "`n").Trim())) {
        New-Item -ItemType Directory -Force -Path $p.Root | Out-Null
        $what = 'tạo lại my.ini (đang bị mất)'
        if ($have) { Copy-Item -LiteralPath $p.Ini -Destination ($p.Ini + '.bak-' + (Get-Date -Format 'yyyyMMdd-HHmmss')) -Force; $what = 'ghi lại my.ini cho đúng đường dẫn và cổng (bản cũ lưu thành my.ini.bak-...)' }
        [IO.File]::WriteAllText($p.Ini, $want, (New-Object System.Text.UTF8Encoding($false)))
        & $note $what
    } else { Log '      my.ini đúng.' 'Gray' }

    # [4] Thư mục dữ liệu
    Log '      [4/6] Kiểm tra thư mục dữ liệu ...' 'Gray'
    $initialized = (Test-Path -LiteralPath (Join-Path $p.Data 'ibdata1')) -or (Test-Path -LiteralPath (Join-Path $p.Data 'mysql.ibd'))
    if (-not $initialized) {
        $dbName = Get-EnvValue 'DB_DATABASE'; if (-not $dbName) { $dbName = 'qlbh' }
        if ((Test-Path -LiteralPath $p.Data) -and (@(Get-ChildItem -LiteralPath $p.Data -Force -ErrorAction SilentlyContinue).Count -gt 0)) {
            if (Test-Path -LiteralPath (Join-Path $p.Data $dbName)) {
                return (& $result $false 'data' "Thư mục dữ liệu MySQL có database '$dbName' nhưng thiếu file hệ thống (ibdata1) nên không khởi động được." "KHÔNG xóa thư mục $($p.Data). Khôi phục từ bản sao lưu trong C:\ProgramData\QLBH\backup (hoặc chép lại thư mục data đầy đủ),`r`nrồi bấm lại 'Kiểm tra & tự sửa lỗi'." '')
            }
            Stop-Service QLBHMySQL -Force -ErrorAction SilentlyContinue
            $bk = $p.Data + '-hong-' + (Get-Date -Format 'yyyyMMdd-HHmmss')
            Move-Item -LiteralPath $p.Data -Destination $bk -Force
            & $note "dời thư mục dữ liệu rỗng/hỏng sang $bk (không có database nào của QLBH trong đó)"
        }
        Log '      Khởi tạo dữ liệu MySQL mới ...' 'RoyalBlue'
        $io = (& $p.Server "--defaults-file=$($p.Ini)" --initialize-insecure 2>&1 | Out-String); $ic = $LASTEXITCODE
        if ($ic -ne 0) {
            $logTail = ''; if (Test-Path -LiteralPath $p.Log) { $logTail = Get-TextTail ((Get-Content -LiteralPath $p.Log -Tail 30 -ErrorAction SilentlyContinue) -join "`r`n") 12 }
            return (& $result $false 'unknown' "Khởi tạo dữ liệu MySQL thất bại (mã $ic)." "Chụp các dòng lỗi ở trên gửi lại để xử lý tiếp.`r`nThử Bảo trì > Sửa / cài lại MySQL sau khi tắt phần mềm diệt virus tạm thời cho thư mục C:\ProgramData\QLBH." ((Get-TextTail $io 12) + "`r`n" + $logTail))
        }
        $reinit = $true; & $note 'khởi tạo thư mục dữ liệu MySQL mới'
    } else { Log '      Dữ liệu đã khởi tạo.' 'Gray' }

    # [5] Service (lỗi cấu hình: đăng ký lại cho đúng đường dẫn)
    Log '      [5/6] Kiểm tra service QLBHMySQL ...' 'Gray'
    $svc = Get-Service -Name QLBHMySQL -ErrorAction SilentlyContinue
    $needReg = (-not $svc)
    if ($svc) {
        $bp = (((& sc.exe qc QLBHMySQL 2>&1 | Out-String) -split "`r?`n") | Where-Object { $_ -match 'BINARY_PATH_NAME' } | Select-Object -First 1)
        if (-not $bp -or ($bp -notlike "*$($p.Server)*") -or ($bp -notlike "*$($p.Ini)*")) { $needReg = $true; Log "      Service đang trỏ sai: $bp" 'DarkOrange' }
    }
    if ($needReg) {
        if ($svc) { Stop-Service QLBHMySQL -Force -ErrorAction SilentlyContinue; & sc.exe delete QLBHMySQL 2>&1 | Out-Null; Start-Sleep -Seconds 2 }
        & $p.Server --install QLBHMySQL "--defaults-file=$($p.Ini)" 2>&1 | Out-Null
        if ($LASTEXITCODE -ne 0) { return (& $result $false 'unknown' "Không đăng ký được service QLBHMySQL (mã $LASTEXITCODE)." "Đóng cửa sổ Services (services.msc) nếu đang mở, rồi bấm lại." '') }
        Set-Service -Name QLBHMySQL -StartupType Automatic
        & $note 'đăng ký lại service QLBHMySQL đúng đường dẫn mysqld.exe và my.ini'
    } else { Log '      Service đăng ký đúng.' 'Gray' }
    Stop-Service QLBHMySQL -Force -ErrorAction SilentlyContinue

    # [6] Khởi động thử để thấy lỗi thật, tự xử lý nếu nhận ra nguyên nhân
    $probe = $null
    for ($attempt = 1; $attempt -le 2; $attempt++) {
        Log "      [6/6] Chạy thử mysqld (lần $attempt) để đọc lỗi thật ..." 'Gray'
        $probe = Test-MySqlConsoleStart $Port
        if ($probe.Up) { break }
        if ($attempt -ge 2) { break }
        $txt = [string] $probe.Text; $ex = $probe.ExitCode
        if (($ex -in @(-1073741515, -1073741701, -1073741502)) -or ($txt -match 'vcruntime|msvcp|0xc0000135')) {
            if ($Online -and -not $reinstalled) {
                if (-not (Test-VcRuntime)) { [void] (Install-VcRuntime); & $note 'cài Microsoft Visual C++ Runtime (x64)' }
                Install-MySqlFiles; $reinstalled = $true; & $note 'cài lại chương trình MySQL 8.4 (thiếu DLL)'; continue
            }
            break
        }
        elseif ($txt -match 'Permission denied|Access is denied|errno: 13|Operating system error number 5|Can.t create/write') {
            & icacls.exe $p.Root /grant '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' /T /C /Q 2>&1 | Out-Null
            & $note 'cấp lại quyền Full Control (SYSTEM, Administrators) cho thư mục MySQL'; continue
        }
        else { break }
    }
    $tailText = Get-TextTail ([string] $probe.Text) 14
    if (-not $probe.Up) {
        $txt = [string] $probe.Text; $ex = $probe.ExitCode
        if (($ex -in @(-1073741515, -1073741701, -1073741502)) -or ($txt -match 'vcruntime|msvcp|0xc0000135')) {
            return (& $result $false 'library' 'MySQL thiếu thư viện DLL khi chạy (lỗi thư viện / bộ cài).' $reinstallHow $tailText)
        }
        if ($txt -match 'already in use|Address already|another mysqld|bind\(\)') {
            return (& $result $false 'port' "Cổng $Port vẫn bị chiếm khi MySQL khởi động." "Tắt chương trình đang dùng cổng $Port (Task Manager) hoặc đổi DB_PORT trong .env rồi bấm lại." $tailText)
        }
        if ($txt -match "doesn.t exist|data dictionary|Cannot open datafile|ibdata1|redo log|corrupt|innodb.*(error|fail)|Incorrect information|Can.t find file") {
            return (& $result $false 'data' 'Dữ liệu MySQL bị hỏng hoặc không khớp (xem các dòng lỗi bên dưới).' "KHÔNG xóa thư mục $($p.Data). Khôi phục từ bản sao lưu trong C:\ProgramData\QLBH\backup.`r`nNếu chưa có dữ liệu quan trọng: đổi tên thư mục data thành data-hong rồi bấm lại (tự tạo mới)." $tailText)
        }
        if ($txt -match 'unknown variable|unknown option') {
            return (& $result $false 'config' 'my.ini có tùy chọn MySQL không nhận ra.' "Đã ghi my.ini chuẩn nhưng vẫn lỗi: xóa $($p.Ini) rồi bấm lại, hoặc gửi các dòng lỗi bên dưới để xử lý." $tailText)
        }
        return (& $result $false 'unknown' "mysqld.exe tự thoát khi chạy thử (mã $ex)." "Chụp các dòng lỗi bên dưới gửi lại để xử lý tiếp.`r`nKiểm tra phần mềm diệt virus có chặn C:\ProgramData\QLBH\mysql\bin\mysqld.exe không." $tailText)
    }
    # Chạy thử được => bật service thật
    try { Start-Service -Name QLBHMySQL -ErrorAction Stop } catch { return (& $result $false 'config' ("Chạy thử mysqld được nhưng service không bật được: " + $_.Exception.Message) "Mở services.msc, kiểm tra QLBHMySQL chạy bằng tài khoản Local System.`r`nHoặc bấm lại 'Kiểm tra & tự sửa lỗi'." $tailText) }
    for ($i = 0; $i -lt 40; $i++) { if (Test-Tcp '127.0.0.1' $Port 300) { break }; Start-Sleep -Seconds 1 }
    if (-not (Test-Tcp '127.0.0.1' $Port 500)) { return (& $result $false 'unknown' "Service chạy nhưng cổng $Port chưa mở." "Xem $($p.Log)." $tailText) }
    [void] (Ensure-Database)
    return (& $result $true 'none' "MySQL đã chạy ở cổng $Port." '' '')
}

# Đếm tài khoản trong CSDL của ứng dụng. Trả về $null nếu không đọc được (sai mật khẩu, MySQL chưa chạy ...).
function Get-AppDbState {
    $mysql = (Get-MySqlPaths).Client
    if (-not (Test-Path -LiteralPath $mysql)) { return $null }
    $port = Get-EnvValue 'DB_PORT'; if (-not $port) { $port = '3307' }
    $db = Get-EnvValue 'DB_DATABASE'; if (-not $db) { $db = 'qlbh' }
    $user = Get-EnvValue 'DB_USERNAME'; if (-not $user) { $user = 'root' }
    $pass = Get-EnvValue 'DB_PASSWORD'
    $a = @('--no-defaults', '--protocol=TCP', '--host=127.0.0.1', "--port=$port", "--user=$user")
    if ($pass) { $a += "--password=$pass" }
    $a += @('--batch', '--skip-column-names', "--database=$db", '-e', 'SELECT COUNT(*) FROM users;')
    $out = ((& $mysql @a 2>&1 | Out-String) -split "`r?`n" | Where-Object { $_.Trim() } | Select-Object -Last 1)
    if ($LASTEXITCODE -eq 0 -and $out -match '^\d+$') { return [pscustomobject]@{ Users = [int] $out; Tables = $true } }
    if ($out -match "doesn.t exist|Unknown database") { return [pscustomobject]@{ Users = 0; Tables = $false } }
    return $null
}
