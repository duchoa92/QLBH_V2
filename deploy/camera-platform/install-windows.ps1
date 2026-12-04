<#
.SYNOPSIS
    Cai nen tang camera cua QLBH tren Windows: Python venv rieng, thu vien AI, model nhan dien khuon mat (YuNet + SFace),
    FFmpeg, MediaMTX va tac vu nen. Dich vu nhan dien + dem luot khach chi CHAY khi Cai dat bat nhan dien va co camera;
    tat nhan dien thi dich vu tu dung (xem control-windows.ps1).

        powershell -ExecutionPolicy Bypass -File .\deploy\camera-platform\install-windows.ps1

.PARAMETER Version   Phien ban MediaMTX.
.PARAMETER Standby   Chi cai thanh phan, khong khoi chay va khong dong bo theo Cai dat
                     (scripts\install-windows.ps1 dung che do nay vi luc do chua co database/camera).
#>
[CmdletBinding()]
param(
    [string]$Version = '1.16.1',
    [switch]$Standby
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$root = Split-Path -Parent $PSScriptRoot
$project = Split-Path -Parent $root
$runtime = Join-Path $PSScriptRoot 'runtime'
$aiRoot = Join-Path $project 'camera-intelligence'
$venv = Join-Path $aiRoot '.venv'
$python = Join-Path $venv 'Scripts\python.exe'
$aiLauncher = Join-Path $aiRoot 'run-windows.ps1'
$taskRegistrar = Join-Path $PSScriptRoot 'register-windows-task.ps1'
$controlScript = Join-Path $PSScriptRoot 'control-windows.ps1'
$taskName = 'QLBH Camera Intelligence'

function Step($text) { Write-Host "`n==> $text" -ForegroundColor Cyan }

# Giu Python, pip packages va model trong camera-intelligence; khong dong vao Python cua he thong.
if (-not (Test-Path $aiRoot)) { throw 'Thieu thu muc camera-intelligence.' }
if (-not (Test-Path $aiLauncher)) { throw 'Thieu camera-intelligence\run-windows.ps1.' }
if (-not (Test-Path $taskRegistrar)) { throw 'Thieu deploy\camera-platform\register-windows-task.ps1.' }
if (-not (Test-Path $controlScript)) { throw 'Thieu deploy\camera-platform\control-windows.ps1.' }

function Test-PythonExe($exe, $prefixArgs) {
    # Tra ve phien ban "3.x" neu la Python 64-bit 3.10 - 3.14, nguoc lai $null. Chi dua vao ket qua in ra.
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        # Khong dung dau nhay trong ma Python: Windows PowerShell 5.1 se xoa dau nhay kep khi truyen cho exe.
        $out = & $exe @prefixArgs -c 'import sys; print(sys.version_info[0], sys.version_info[1], sys.maxsize > 2**32)' 2>$null
        if ($LASTEXITCODE -ne 0 -or -not $out) { return $null }
        if ("$out".Trim() -match '^3 (\d+) True$' -and [int]$Matches[1] -ge 10 -and [int]$Matches[1] -le 14) { return "3.$($Matches[1])" }
    } catch { } finally { $ErrorActionPreference = $previous }
    return $null
}

function Get-PythonVersion {
    # 1) py launcher (py.exe in loi ra stderr khi chua co runtime; Test-PythonExe da bo qua loi nay).
    $py = Get-Command py -ErrorAction SilentlyContinue
    if ($py) {
        foreach ($candidate in @('3.14', '3.13', '3.12', '3.11', '3.10')) {
            if (Test-PythonExe $py.Source @("-$candidate")) {
                return [PSCustomObject]@{ Launcher = $py.Source; Args = @("-$candidate"); Version = $candidate }
            }
        }
    }
    # 2) python.exe cai san nhung khong dang ky voi py launcher (cai theo user, MSI/winget, thieu launcher...).
    $paths = New-Object System.Collections.Generic.List[string]
    foreach ($minor in 14, 13, 12, 11, 10) {
        $paths.Add((Join-Path $env:LOCALAPPDATA "Programs\Python\Python3$minor\python.exe"))
        $paths.Add((Join-Path $env:ProgramFiles "Python3$minor\python.exe"))
        $paths.Add("C:\Python3$minor\python.exe")
    }
    foreach ($cmd in @(Get-Command python -All -ErrorAction SilentlyContinue)) {
        if ($cmd.Source -and $cmd.Source -notmatch 'WindowsApps') { $paths.Add($cmd.Source) }   # bo qua stub Microsoft Store
    }
    foreach ($exe in $paths) {
        if (-not (Test-Path -LiteralPath $exe)) { continue }
        $ver = Test-PythonExe $exe @()
        if ($ver) { return [PSCustomObject]@{ Launcher = $exe; Args = @(); Version = $ver } }
    }
    return $null
}

function Update-SessionPath {
    $env:PATH = [Environment]::GetEnvironmentVariable('PATH', 'Machine') + ';' + [Environment]::GetEnvironmentVariable('PATH', 'User')
}

Step 'Kiem tra Python 64-bit (3.10 - 3.14)'
$found = Get-PythonVersion
$offlineCamera = Join-Path $project 'offline\camera'
if (-not $found) {
    # Bo cai Python di kem goi offline (khong can Internet)
    $offlinePython = Get-ChildItem -LiteralPath $offlineCamera -Filter 'python-3.*-amd64.exe' -File -ErrorAction SilentlyContinue | Sort-Object Name -Descending | Select-Object -First 1
    if ($offlinePython) {
        Write-Host "    Cai Python tu goi offline ($($offlinePython.Name))..."
        $pyProc = Start-Process -FilePath $offlinePython.FullName -ArgumentList '/quiet', 'InstallAllUsers=1', 'PrependPath=1', 'Include_launcher=1', 'Include_test=0' -Wait -PassThru
        Update-SessionPath
        $found = Get-PythonVersion
        if (-not $found) { Write-Host "    Cai Python offline xong (ma $($pyProc.ExitCode)) nhung chua tim thay python.exe; thu cach khac..." -ForegroundColor Yellow }
    }
}
if (-not $found) {
    $winget = Get-Command winget -ErrorAction SilentlyContinue
    if ($winget) {
        Write-Host '    Chua co Python dung dung; dang cai Python 3.12 bang winget (vai phut)...'
        $previousWinget = $ErrorActionPreference
        $ErrorActionPreference = 'Continue'
        & $winget.Source install --id Python.Python.3.12 -e --silent --accept-package-agreements --accept-source-agreements
        Update-SessionPath
        $found = Get-PythonVersion
        if (-not $found) {
            Write-Host '    Winget bao da cai nhung khong tim thay python.exe dung duoc; cai lai (--force)...' -ForegroundColor Yellow
            & $winget.Source install --id Python.Python.3.12 -e --force --silent --accept-package-agreements --accept-source-agreements
            Update-SessionPath
            $found = Get-PythonVersion
        }
        $ErrorActionPreference = $previousWinget
    }
}
if (-not $found) { throw 'Khong tim thay Python 64-bit 3.10 - 3.14. Go Python cu (Settings > Apps), cai lai Python 64-bit 3.12 tu python.org (tick "Install launcher for all users" va "Add python.exe to PATH"), mo lai PowerShell roi chay lai lenh nay.' }
Write-Host "    Dung Python $($found.Version) ($($found.Launcher))"

function Stop-PlatformProcesses {
    & $controlScript -Action Stop | Out-Null
}

# Ban cai cu co the bi hong (pip/pydantic mat file sau khi cai do hoac bi antivirus xoa). Neu venv khong chay duoc pip
# hoac khong import duoc cac thu vien that, xoa va tao lai thay vi bao "da cai".
$venvHealthy = $false
if (Test-Path $python) {
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    & $python -m pip --version 2>$null | Out-Null
    $venvHealthy = ($LASTEXITCODE -eq 0)
    $ErrorActionPreference = $previous
    if (-not $venvHealthy) {
        Write-Host '    Moi truong Python cu bi hong (pip khong chay duoc); dang xoa va tao lai...' -ForegroundColor Yellow
        Stop-PlatformProcesses
        Remove-Item -LiteralPath $venv -Recurse -Force
    }
}
if (-not (Test-Path $python)) {
    Step 'Tao moi truong Python rieng (camera-intelligence\.venv)'
    & $found.Launcher @($found.Args) -m venv $venv
    if ($LASTEXITCODE -ne 0) { throw 'Khong tao duoc moi truong ao Python cho Camera Intelligence.' }
}

# Probe import THAT (from pydantic import BaseModel): "import pydantic" van qua duoc khi thu muc pydantic rong.
$dependencyProbe = 'import fastapi, uvicorn, yaml, numpy, openvino, PIL, cv2; from pydantic import BaseModel'
$previous = $ErrorActionPreference
$ErrorActionPreference = 'Continue'
& $python -c $dependencyProbe 2>$null
$dependencyExitCode = $LASTEXITCODE
$ErrorActionPreference = $previous
if ($dependencyExitCode -ne 0) {
    Step 'Cai thu vien Camera Intelligence (FastAPI, OpenVINO, OpenCV...) - can Internet, co the mat vai phut'
    # Bo proxy gia 127.0.0.1:9 (con sot tu moi truong phat trien) chi trong tien trinh nay; giu proxy that cua may.
    $clearedProxy = @{}
    foreach ($proxyName in @('HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY', 'http_proxy', 'https_proxy', 'all_proxy')) {
        $proxyValue = [Environment]::GetEnvironmentVariable($proxyName, 'Process')
        if ($proxyValue -match '^https?://127\.0\.0\.1:9/?$') {
            $clearedProxy[$proxyName] = $proxyValue
            [Environment]::SetEnvironmentVariable($proxyName, $null, 'Process')
        }
    }
    try {
        # --isolated bo qua PIP_NO_INDEX cap may; goi da ghim phien ban nen pip khong tai lai goi da dung.
        $installExitCode = 1
        $wheelDir = Join-Path $offlineCamera 'wheels'
        if (Test-Path -LiteralPath $wheelDir) {
            Write-Host '    Cai tu goi offline (offline\camera\wheels), khong can Internet...'
            & $python -m pip --isolated install --no-index --find-links $wheelDir --only-binary=:all: -r (Join-Path $aiRoot 'requirements.txt')
            $installExitCode = $LASTEXITCODE
            if ($installExitCode -ne 0) { Write-Host '    Goi offline khong khop phien ban Python (can Python 3.12). Thu tai tu Internet...' -ForegroundColor Yellow }
        }
        if ($installExitCode -ne 0) {
            & $python -m pip --isolated install --index-url 'https://pypi.org/simple' --only-binary=:all: --retries 5 --timeout 30 -r (Join-Path $aiRoot 'requirements.txt')
            $installExitCode = $LASTEXITCODE
        }
    } finally {
        foreach ($proxyName in $clearedProxy.Keys) {
            [Environment]::SetEnvironmentVariable($proxyName, $clearedProxy[$proxyName], 'Process')
        }
    }
    if ($installExitCode -ne 0) {
        throw 'Khong cai duoc thu vien Camera Intelligence. Kiem tra Internet/DNS toi files.pythonhosted.org (va proxy neu co) roi chay lai. May offline: chep thu muc camera-intelligence\.venv tu may khac cung phien ban Python.'
    }
    & $python -c $dependencyProbe
    if ($LASTEXITCODE -ne 0) { throw 'Da cai thu vien nhung kiem tra import van that bai. Xoa camera-intelligence\.venv roi chay lai.' }
} else {
    Write-Host '    Thu vien Python da day du, bo qua tai lai.'
}

Step 'Tai/kiem tra model nhan dien khuon mat'
& $python (Join-Path $aiRoot 'tools\fetch_models.py')
if ($LASTEXITCODE -ne 0) { throw 'Khong tai hoac xac minh duoc model khuon mat da duyet.' }

Step 'FFmpeg (ban LGPL, nam rieng trong du an)'
New-Item -ItemType Directory -Force -Path $runtime | Out-Null
$ffmpegRoot = Join-Path $runtime 'ffmpeg'
$ffmpegExe = Get-ChildItem -Path $ffmpegRoot -Filter 'ffmpeg.exe' -File -Recurse -ErrorAction SilentlyContinue | Select-Object -First 1
if (-not $ffmpegExe -and -not (Get-Command ffmpeg -ErrorAction SilentlyContinue)) {
    $ffmpegZip = Join-Path $runtime 'ffmpeg-win64-lgpl-shared.zip'
    $offlineFfmpeg = Get-ChildItem -LiteralPath $offlineCamera -Filter 'ffmpeg-*.zip' -File -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($offlineFfmpeg) { Copy-Item -LiteralPath $offlineFfmpeg.FullName -Destination $ffmpegZip -Force }
    else { Invoke-WebRequest -Uri 'https://github.com/BtbN/FFmpeg-Builds/releases/download/latest/ffmpeg-master-latest-win64-lgpl-shared.zip' -OutFile $ffmpegZip }
    New-Item -ItemType Directory -Force -Path $ffmpegRoot | Out-Null
    Expand-Archive -LiteralPath $ffmpegZip -DestinationPath $ffmpegRoot -Force
    Remove-Item -LiteralPath $ffmpegZip -Force
    $ffmpegExe = Get-ChildItem -Path $ffmpegRoot -Filter 'ffmpeg.exe' -File -Recurse -ErrorAction SilentlyContinue | Select-Object -First 1
    if (-not $ffmpegExe) { throw 'Goi FFmpeg khong chua ffmpeg.exe.' }
} else {
    Write-Host '    Da co FFmpeg.'
}

Step "MediaMTX $Version (may chu video WebRTC)"
$exe = Join-Path $runtime 'mediamtx.exe'
if (-not (Test-Path $exe)) {
    $zip = Join-Path $env:TEMP "mediamtx_v$Version`_windows_amd64.zip"
    $offlineMtx = Get-ChildItem -LiteralPath $offlineCamera -Filter 'mediamtx_v*_windows_amd64.zip' -File -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($offlineMtx) { Copy-Item -LiteralPath $offlineMtx.FullName -Destination $zip -Force }
    else {
    Invoke-WebRequest -Uri "https://github.com/bluenviron/mediamtx/releases/download/v$Version/mediamtx_v$Version`_windows_amd64.zip" -OutFile $zip
    }
    Expand-Archive -LiteralPath $zip -DestinationPath $runtime -Force
    Remove-Item -LiteralPath $zip -Force -ErrorAction SilentlyContinue
    if (-not (Test-Path $exe)) { throw 'Goi MediaMTX khong chua mediamtx.exe.' }
} else {
    Write-Host '    Da co MediaMTX.'
}

Step 'Tac vu tu chay khi dang nhap Windows'
$taskRegistered = $false
try {
    & $taskRegistrar -ProjectRoot $project | Out-Null
    $taskRegistered = $true
} catch {
    Write-Warning "Khong tao duoc tac vu khoi dong cung Windows: $($_.Exception.Message)"
    Write-Warning 'Chay lai script nay bang PowerShell Administrator de bat tu khoi dong sau khi dang nhap Windows.'
}

# Tim PHP của runtime FrankenPHP; tác vụ nền có thể có PATH ngắn hơn terminal.
$phpCommand = Get-Command php -ErrorAction SilentlyContinue
$php = if ($phpCommand) { $phpCommand.Source } else { $null }
$phpIniPath = $null
if (-not $php) {
    $stateFile = 'C:\ProgramData\QLBH\frankenphp\runtime.json'
    if (Test-Path $stateFile) {
        try {
            $st = Get-Content -LiteralPath $stateFile -Raw | ConvertFrom-Json
            $candidate = $st.php_cli
            if ($candidate -and (Test-Path -LiteralPath $candidate)) { $php = $candidate }
            if ($st.php_ini -and (Test-Path -LiteralPath $st.php_ini)) { $phpIniPath = $st.php_ini }
        } catch { }
    }
}

if ($Standby -or -not $php) {
    # Chua co database/camera: de nen tang o trang thai cho, tat tac vu cho den khi Cai dat bat nhan dien.
    if ($taskRegistered) { Disable-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue | Out-Null }
    if (-not $php -and -not $Standby) { Write-Warning 'Khong tim thay PHP nen chua dong bo duoc theo Cai dat.' }
    Write-Host ''
    Write-Host 'Da cai xong Camera Platform (che do cho). Nen tang se TU CHAY khi trong QLBH ban bat "Nhan dien khuon mat",' -ForegroundColor Green
    Write-Host 'bat "Camera cua", them camera RTSP roi bam Luu; tat nhan dien thi no tu dung.' -ForegroundColor Green
    exit 0
}

Step 'Dong bo theo Cai dat QLBH (chay neu nhan dien dang bat va co camera, dung neu dang tat)'
Push-Location $project
try {
    if ($phpIniPath) { & $php -c $phpIniPath (Join-Path $project 'artisan') camera-platform:sync } else { & $php (Join-Path $project 'artisan') camera-platform:sync }
    $syncExitCode = $LASTEXITCODE
} finally {
    Pop-Location
}
if ($syncExitCode -ne 0) {
    Write-Warning 'Chua dong bo duoc theo Cai dat (database/camera chua san sang). Nen tang se tu chay khi ban luu cau hinh camera trong Cai dat.'
    if ($taskRegistered) { Disable-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue | Out-Null }
}
Write-Host ''
Write-Host 'Hoan tat. Bat/tat nhan dien trong Cai dat se tu khoi chay/dung Camera Platform.' -ForegroundColor Green