<#
.SYNOPSIS
    QLBH Server Manager - quan ly FrankenPHP, MySQL va tac vu Windows.
#>
[CmdletBinding()]
param()
$ErrorActionPreference = 'Continue'
$stateFile = 'C:\ProgramData\QLBH\frankenphp\runtime.json'
$appRoot = 'C:\QLBH'
$tasks = @('QLBH Helper', 'QLBH Laravel Scheduler', 'QLBH Camera Stack', 'QLBH Camera Intelligence')
function Pause-Manager { Read-Host 'Nhan Enter de tiep tuc' | Out-Null }
function Is-Admin { $p = [Security.Principal.WindowsPrincipal] [Security.Principal.WindowsIdentity]::GetCurrent(); return $p.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator) }
function Get-State { if (-not (Test-Path -LiteralPath $stateFile)) { return $null }; try { return Get-Content -LiteralPath $stateFile -Raw | ConvertFrom-Json } catch { return $null } }
function Get-WebStatus {
    $state = Get-State; if (-not $state) { return [pscustomobject]@{ State='Chua cau hinh'; Http='-'; Time='-' } }
    $process = Get-Process frankenphp -ErrorAction SilentlyContinue | Select-Object -First 1; $http='offline'; $time='-'
    try { $r = & curl.exe --noproxy '*' --max-time 6 -sS -o NUL -w '%{http_code} %{time_total}' "http://127.0.0.1:$($state.port)/login"; $p=$r -split ' '; $http=$p[0]; if ($p.Count -gt 1) { $time="$($p[1]) giay" } } catch { }
    return [pscustomobject]@{ State=if ($process) {'Dang chay'} else {'Da dung'}; Http=$http; Time=$time }
}
function Show-Status {
    Clear-Host; Write-Host 'QLBH SERVER MANAGER' -ForegroundColor Cyan; Write-Host ('Source: '+$appRoot)
    $state=Get-State; $web=Get-WebStatus; $mysql=Get-Service -Name QLBHMySQL -ErrorAction SilentlyContinue
    Write-Host ''; Write-Host ('FrankenPHP: {0} | HTTP: {1} | {2}' -f $web.State,$web.Http,$web.Time) -ForegroundColor $(if ($web.Http -in '200','302') {'Green'} else {'Yellow'})
    Write-Host ('MySQL QLBHMySQL: '+$(if ($mysql) { "$($mysql.Status) ($($mysql.StartType))" } else {'Khong tim thay service'})) -ForegroundColor $(if ($mysql -and $mysql.Status -eq 'Running') {'Green'} else {'Yellow'})
    if ($state) { Write-Host ('Web port: '+$state.port+' | Runtime: '+$state.runtime) }; Write-Host ''; Write-Host 'Tac vu Windows:'
    foreach ($name in $tasks) { $task=Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue; Write-Host (' - {0}: {1}' -f $name,$(if($task){$task.State}else{'Chua cai'})) }; Write-Host ''
}
function Start-Web { $state=Get-State; if(-not $state){Write-Host 'Chua cau hinh FrankenPHP.' -ForegroundColor Red;return}; if(Get-Process frankenphp -ErrorAction SilentlyContinue){Write-Host 'FrankenPHP dang chay.' -ForegroundColor Yellow;return}; Start-Process -FilePath $state.runtime -ArgumentList 'run','--config',$state.caddyfile -WorkingDirectory (Split-Path -Parent $state.runtime) -WindowStyle Hidden; Start-Sleep -Seconds 2; Write-Host 'Da gui lenh khoi dong FrankenPHP.' -ForegroundColor Green }
function Stop-Web { $p=Get-Process frankenphp -ErrorAction SilentlyContinue; if(-not $p){Write-Host 'FrankenPHP da dung.' -ForegroundColor Yellow;return}; $p|Stop-Process -Force; Write-Host 'Da dung FrankenPHP.' -ForegroundColor Green }
function Restart-Web { Stop-Web; Start-Sleep -Seconds 1; Start-Web }
function Start-MySql { if(-not(Is-Admin)){Write-Host 'Can Run as administrator de dieu khien MySQL.' -ForegroundColor Yellow;return}; Start-Service -Name QLBHMySQL; Write-Host 'Da gui lenh khoi dong MySQL.' -ForegroundColor Green }
function Stop-MySql { if(-not(Is-Admin)){Write-Host 'Can Run as administrator de dieu khien MySQL.' -ForegroundColor Yellow;return}; if((Read-Host 'Go DUNG de dung MySQL') -eq 'DUNG'){Stop-Service -Name QLBHMySQL -Force;Write-Host 'Da dung MySQL.' -ForegroundColor Yellow} }
function Run-Doctor { & powershell.exe -NoProfile -ExecutionPolicy Bypass -File (Join-Path $appRoot 'scripts\qlbh-doctor-frankenphp.ps1') }
function Open-Logs { $path=Join-Path $appRoot 'storage\logs\laravel.log'; if(Test-Path -LiteralPath $path){Start-Process notepad.exe -ArgumentList $path}else{Write-Host 'Chua co laravel.log.' -ForegroundColor Yellow} }
function Open-Web { $state=Get-State; if(-not $state){Write-Host 'Chua cau hinh FrankenPHP.' -ForegroundColor Red;return}; Start-Web; Start-Process ("http://127.0.0.1:$($state.port)/") }
do { Show-Status; Write-Host '[1] Lam moi trang thai';Write-Host '[2] Khoi dong FrankenPHP';Write-Host '[3] Dung FrankenPHP';Write-Host '[4] Khoi dong lai FrankenPHP';Write-Host '[5] Khoi dong MySQL';Write-Host '[6] Dung MySQL';Write-Host '[7] Kiem tra doctor';Write-Host '[8] Mo log Laravel';Write-Host '[9] Mo trang web';Write-Host '[0] Thoat';$choice=Read-Host 'Chon';switch($choice){'1'{};'2'{Start-Web;Pause-Manager};'3'{Stop-Web;Pause-Manager};'4'{Restart-Web;Pause-Manager};'5'{Start-MySql;Pause-Manager};'6'{Stop-MySql;Pause-Manager};'7'{Run-Doctor;Pause-Manager};'8'{Open-Logs;Pause-Manager};'9'{Open-Web;Pause-Manager}} } while($choice -ne '0')