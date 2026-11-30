<#
.SYNOPSIS
    Bat/tat nen tang camera (MediaMTX + Camera Intelligence: nhan dien khuon mat va dem luot khach) tren Windows.
    Trang Cai dat cua QLBH goi script nay (qua App\Support\CameraPlatform) khi luu cau hinh camera hoac bat/tat nhan dien.

        powershell -ExecutionPolicy Bypass -File control-windows.ps1 -Action Start|Stop|Restart|Refresh|Status

    Ma thoat: 0 = thanh cong, 2 = nen tang chua duoc cai (chay install-windows.ps1), 3 = chua co config.yaml.
    Stop con TAT tac vu "QLBH Camera Intelligence" de nen tang khong tu chay lai khi dang nhap Windows;
    Start bat lai tac vu do.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)]
    [ValidateSet('Start', 'Stop', 'Restart', 'Refresh', 'Status')]
    [string]$Action
)

$ErrorActionPreference = 'Stop'
$deploy = Split-Path -Parent $PSScriptRoot
$project = Split-Path -Parent $deploy
$runtime = Join-Path $PSScriptRoot 'runtime'
$aiRoot = Join-Path $project 'camera-intelligence'
$python = Join-Path $aiRoot '.venv\Scripts\python.exe'
$config = Join-Path $aiRoot 'config.yaml'
$launcher = Join-Path $aiRoot 'run-windows.ps1'
$mediaMtx = Join-Path $runtime 'mediamtx.exe'
$taskRegistrar = Join-Path $PSScriptRoot 'register-windows-task.ps1'
$refreshScript = Join-Path $PSScriptRoot 'refresh-windows.ps1'
$taskName = 'QLBH Camera Intelligence'

function Test-Installed {
    return (Test-Path $python) -and (Test-Path $mediaMtx) -and (Test-Path $launcher) -and (Test-Path $taskRegistrar)
}

function Test-WorkerListening {
    return [bool](Get-NetTCPConnection -LocalPort 9070 -State Listen -ErrorAction SilentlyContinue)
}

function Stop-PlatformProcesses {
    # venv\Scripts\python.exe chi la bo khoi chay, python that la tien trinh con (khong nam trong .venv),
    # nen nhan dien worker theo dong lenh "app.main" + thu muc camera-intelligence.
    $venvPrefix = (Join-Path $aiRoot '.venv') + '\'
    Get-CimInstance Win32_Process -ErrorAction SilentlyContinue | ForEach-Object {
        $exe = [string]$_.ExecutablePath
        $cmd = [string]$_.CommandLine
        $isWorker = $cmd -and $cmd.IndexOf('app.main', [StringComparison]::OrdinalIgnoreCase) -ge 0 -and $cmd.IndexOf($aiRoot, [StringComparison]::OrdinalIgnoreCase) -ge 0
        $isVenvPython = $exe -and $exe.StartsWith($venvPrefix, [StringComparison]::OrdinalIgnoreCase)
        $isLauncher = $cmd -and $cmd.IndexOf('run-windows.ps1', [StringComparison]::OrdinalIgnoreCase) -ge 0 -and $_.ProcessId -ne $PID
        $isMediaMtx = $exe -and $exe.Equals($mediaMtx, [StringComparison]::OrdinalIgnoreCase)
        if ($isWorker -or $isVenvPython -or $isLauncher -or $isMediaMtx) {
            Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue
        }
    }
    # Cho cong 9070 duoc giai phong toi da ~10 giay.
    for ($i = 0; $i -lt 20 -and (Test-WorkerListening); $i++) { Start-Sleep -Milliseconds 500 }
}

function Stop-Platform {
    $task = Get-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue
    if ($task) {
        # Tat tac vu de nen tang khong tu bat lai luc dang nhap Windows khi nhan dien dang tat.
        Disable-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue | Out-Null
        Stop-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue
    }
    Stop-PlatformProcesses
}

function Start-Platform {
    if (-not (Test-Installed)) {
        Write-Output 'Camera Platform chua duoc cai. Chay deploy\camera-platform\install-windows.ps1.'
        exit 2
    }
    if (-not (Test-Path $config)) {
        Write-Output 'Chua co camera-intelligence\config.yaml. Luu cau hinh camera trong Cai dat truoc.'
        exit 3
    }
    if (Get-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue) {
        Enable-ScheduledTask -TaskName $taskName | Out-Null
    } else {
        & $taskRegistrar -ProjectRoot $project | Out-Null
    }
    if (Test-WorkerListening) {
        Write-Output 'Camera Platform dang chay.'
        return
    }
    try {
        Start-ScheduledTask -TaskName $taskName
    } catch {
        # Khong co quyen dung Task Scheduler: chay truc tiep launcher (van tu dung lai khi goi Stop).
        $powerShell = Join-Path $env:WINDIR 'System32\WindowsPowerShell\v1.0\powershell.exe'
        Start-Process -FilePath $powerShell -WindowStyle Hidden -ArgumentList @('-NoProfile', '-WindowStyle', 'Hidden', '-ExecutionPolicy', 'Bypass', '-File', $launcher)
    }
    Write-Output 'Da gui lenh khoi chay Camera Platform.'
}

switch ($Action) {
    'Start' { Start-Platform }
    'Stop' {
        Stop-Platform
        Write-Output 'Camera Platform da dung.'
    }
    'Restart' {
        if (-not (Test-Installed)) { Write-Output 'Camera Platform chua duoc cai.'; exit 2 }
        Stop-PlatformProcesses
        Start-Platform
    }
    'Refresh' {
        if (-not (Test-Installed)) { Write-Output 'Camera Platform chua duoc cai.'; exit 2 }
        if (-not (Test-Path $refreshScript)) { throw 'Thieu refresh-windows.ps1.' }
        & $refreshScript
        Write-Output 'MediaMTX da nap lai nguon camera.'
    }
    'Status' {
        if (-not (Test-Installed)) { Write-Output 'not-installed'; exit 2 }
        Write-Output $(if (Test-WorkerListening) { 'running' } else { 'stopped' })
    }
}
exit 0
