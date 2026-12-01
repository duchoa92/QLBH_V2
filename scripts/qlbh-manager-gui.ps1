<#
.SYNOPSIS
    QLBH Server Manager - cửa sổ có nút bấm (co giãn theo màn hình, thu xuống khay hệ thống).
    Mỗi nút điều khiển tự đổi chức năng theo trạng thái (chưa cài -> Cài, đang dừng -> Chạy, đang chạy -> Dừng ...).
    Khung "Bước tiếp theo" hướng dẫn cụ thể việc cần làm khi chưa cấu hình xong.
    Mọi việc nặng chạy ở luồng nền nên cửa sổ không bị đơ. Mở bằng QLBH-Manager.bat (tự xin quyền Administrator).
#>
[CmdletBinding()]
param()
$ErrorActionPreference = 'Continue'
Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing
try { Add-Type -Namespace QlbhNative -Name Dpi -MemberDefinition '[System.Runtime.InteropServices.DllImport("user32.dll")] public static extern bool SetProcessDPIAware();'; [void][QlbhNative.Dpi]::SetProcessDPIAware() } catch { }
[System.Windows.Forms.Application]::EnableVisualStyles()

# Chỉ cho chạy một bản; bấm .bat lần nữa thì báo thay vì mở thêm cửa sổ.
$script:Mutex = New-Object System.Threading.Mutex($false, 'Global\QLBHManagerGui')
if (-not $script:Mutex.WaitOne(0)) {
    [void][System.Windows.Forms.MessageBox]::Show('QLBH Manager đang chạy. Xem biểu tượng QLBH ở khay hệ thống (góc phải thanh taskbar, có thể nằm trong mũi tên ^), bấm đúp để mở cửa sổ.', 'QLBH', 'OK', 'Information')
    exit
}

$script:Root = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$script:LogQueue = New-Object 'System.Collections.Concurrent.ConcurrentQueue[object]'
$script:Sync = [hashtable]::Synchronized(@{ Run = $true; Refresh = $false; ClearCache = $false; Status = $null; Ips = @(); AppUrlProposal = $null })
. (Join-Path $PSScriptRoot 'qlbh-manager-core.ps1')
$script:Busy = $false; $script:Current = $null; $script:Quit = $false; $script:LastStamp = ''; $script:BalloonShown = $false
$script:Ui = $null; $script:Next = $null; $script:LastNext = ''

# ---------- luồng nền ----------
function New-Worker([string] $Code) {
    $rs = [runspacefactory]::CreateRunspace(); $rs.ApartmentState = 'MTA'; $rs.Open()
    $rs.SessionStateProxy.SetVariable('Root', $script:Root)
    $rs.SessionStateProxy.SetVariable('LogQueue', $script:LogQueue)
    $rs.SessionStateProxy.SetVariable('Sync', $script:Sync)
    $ps = [powershell]::Create(); $ps.Runspace = $rs
    $prefix = '$ErrorActionPreference = "Continue"; $script:Root = $Root; $script:LogQueue = $LogQueue; $script:Sync = $Sync; . (Join-Path $Root "scripts\qlbh-manager-core.ps1"); '
    [void] $ps.AddScript($prefix + $Code)
    return [pscustomobject]@{ PS = $ps; RS = $rs; Handle = $ps.BeginInvoke() }
}
function Set-Busy([bool] $Value, [string] $Title = '') {
    $script:Busy = $Value
    $script:form.UseWaitCursor = $Value
    $script:lblBusy.Text = if ($Value) { "Đang xử lý: $Title ..." } else { 'Sẵn sàng' }
    Update-StateButtons
}
function Start-Action([string] $Title, [string] $Code) {
    if ($script:Busy) { Log 'Đang xử lý việc trước, vui lòng chờ ...' 'DarkOrange'; return }
    Set-Busy $true $Title
    Log "▶ $Title ..."
    $w = New-Worker $Code
    $script:Current = [pscustomobject]@{ PS = $w.PS; RS = $w.RS; Handle = $w.Handle; Title = $Title }
}
function Complete-Action {
    $c = $script:Current; $script:Current = $null
    try { [void] $c.PS.EndInvoke($c.Handle) } catch { Log ("Lỗi: " + $_.Exception.Message) 'Firebrick' }
    foreach ($e in $c.PS.Streams.Error) { Log ("Lỗi: " + $e.ToString()) 'Firebrick' }
    $c.PS.Dispose(); $c.RS.Dispose()
    Log "■ $($c.Title) xong." 'DarkGreen'
    Set-Busy $false
    $p = $script:Sync.AppUrlProposal
    if ($p) {
        $script:Sync.AppUrlProposal = $null
        $ask = [System.Windows.Forms.MessageBox]::Show("Đổi APP_URL từ:`n$($p.Old)`nsang:`n$($p.New) ?", 'QLBH', 'YesNo', 'Question')
        if ($ask -eq 'Yes') { Start-Action 'Đổi APP_URL' ("Set-EnvValue 'APP_URL' '" + $p.New + "'; Invoke-ArtisanAction 'config:clear'; Request-Refresh") }
    }
}
function Confirm-Box([string] $Text, [string] $Icon = 'Question') { return ([System.Windows.Forms.MessageBox]::Show($Text, 'QLBH', 'YesNo', $Icon) -eq 'Yes') }

# ---------- biểu tượng khay ----------
function New-DotIcon([string] $ColorName) {
    $bmp = New-Object System.Drawing.Bitmap 16, 16
    $g = [System.Drawing.Graphics]::FromImage($bmp); $g.SmoothingMode = 'AntiAlias'; $g.Clear([System.Drawing.Color]::Transparent)
    $brush = New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromName($ColorName))
    $g.FillEllipse($brush, 1, 1, 14, 14); $brush.Dispose(); $g.Dispose()
    $h = $bmp.GetHicon(); $icon = [System.Drawing.Icon]::FromHandle($h); return $icon
}

# ---------- giao diện (Dock/Flow nên co giãn theo cửa sổ và màn hình) ----------
$script:form = New-Object System.Windows.Forms.Form
$form = $script:form
$form.Text = 'QLBH Server Manager'
$form.Font = New-Object System.Drawing.Font('Segoe UI', 9)
$wa = [System.Windows.Forms.Screen]::PrimaryScreen.WorkingArea
$form.StartPosition = 'Manual'
$form.Size = New-Object System.Drawing.Size([Math]::Min(980, $wa.Width - 40), [Math]::Min(840, $wa.Height - 40))
$form.Location = New-Object System.Drawing.Point(($wa.Left + [int](($wa.Width - $form.Width) / 2)), ($wa.Top + [int](($wa.Height - $form.Height) / 2)))
$form.MinimumSize = New-Object System.Drawing.Size([Math]::Min(640, $wa.Width - 20), [Math]::Min(560, $wa.Height - 20))
$form.Icon = New-DotIcon 'Gray'
$boldFont = New-Object System.Drawing.Font('Segoe UI', 9, [System.Drawing.FontStyle]::Bold)

$main = New-Object System.Windows.Forms.TableLayoutPanel
$main.Dock = 'Fill'; $main.ColumnCount = 1; $main.RowCount = 7; $main.Padding = New-Object System.Windows.Forms.Padding(8)
[void] $main.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Percent', 100)))
for ($i = 0; $i -lt 5; $i++) { [void] $main.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('AutoSize'))) }
[void] $main.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Percent', 100)))
[void] $main.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('AutoSize')))
$form.Controls.Add($main)

# Trạng thái (5 dòng + địa chỉ truy cập)
$status = New-Object System.Windows.Forms.TableLayoutPanel
$status.Dock = 'Fill'; $status.AutoSize = $true; $status.ColumnCount = 3; $status.RowCount = 6
[void] $status.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Absolute', 26)))
[void] $status.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Absolute', 130)))
[void] $status.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Percent', 100)))
$script:dots = @{}; $script:texts = @{}
$names = @(@('web', 'Web (FrankenPHP)'), @('https', 'HTTPS LAN'), @('mysql', 'MySQL'), @('camera', 'Camera AI'), @('tasks', 'Tác vụ nền'))
for ($i = 0; $i -lt $names.Count; $i++) {
    [void] $status.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute', 25)))
    $dot = New-Object System.Windows.Forms.Label; $dot.Text = '●'; $dot.ForeColor = [System.Drawing.Color]::Gray; $dot.Dock = 'Fill'; $dot.TextAlign = 'MiddleCenter'
    $cap = New-Object System.Windows.Forms.Label; $cap.Text = $names[$i][1]; $cap.Dock = 'Fill'; $cap.TextAlign = 'MiddleLeft'; $cap.Font = $boldFont
    $txt = New-Object System.Windows.Forms.Label; $txt.Text = 'Đang kiểm tra ...'; $txt.Dock = 'Fill'; $txt.TextAlign = 'MiddleLeft'; $txt.AutoEllipsis = $true
    $status.Controls.Add($dot, 0, $i); $status.Controls.Add($cap, 1, $i); $status.Controls.Add($txt, 2, $i)
    $script:dots[$names[$i][0]] = $dot; $script:texts[$names[$i][0]] = $txt
}
[void] $status.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute', 58)))
$capUrl = New-Object System.Windows.Forms.Label; $capUrl.Text = 'Địa chỉ truy cập'; $capUrl.Dock = 'Fill'; $capUrl.TextAlign = 'TopLeft'; $capUrl.Font = $boldFont
$script:txtUrls = New-Object System.Windows.Forms.TextBox; $script:txtUrls.Multiline = $true; $script:txtUrls.ReadOnly = $true; $script:txtUrls.Dock = 'Fill'; $script:txtUrls.ScrollBars = 'Vertical'
$status.Controls.Add($capUrl, 1, 5); $status.Controls.Add($script:txtUrls, 2, 5)
$main.Controls.Add($status, 0, 0)

# Khung "Bước tiếp theo" (hướng dẫn cấu hình cụ thể theo trạng thái hiện tại)
$pnlNext = New-Object System.Windows.Forms.TableLayoutPanel
$pnlNext.Dock = 'Fill'; $pnlNext.Height = 92; $pnlNext.ColumnCount = 2; $pnlNext.RowCount = 1; $pnlNext.Margin = New-Object System.Windows.Forms.Padding(0, 8, 0, 0)
[void] $pnlNext.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Percent', 100)))
[void] $pnlNext.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Absolute', 120)))
[void] $pnlNext.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Percent', 100)))
$script:rtbNext = New-Object System.Windows.Forms.RichTextBox
$script:rtbNext.Dock = 'Fill'; $script:rtbNext.ReadOnly = $true; $script:rtbNext.BorderStyle = 'None'; $script:rtbNext.ScrollBars = 'Vertical'; $script:rtbNext.BackColor = [System.Drawing.Color]::FromArgb(240, 240, 240)
$script:rtbNext.Text = 'Đang kiểm tra trạng thái ...'
$script:btnNext = New-Object System.Windows.Forms.Button
$script:btnNext.Text = 'Làm ngay'; $script:btnNext.Dock = 'Fill'; $script:btnNext.Font = $boldFont; $script:btnNext.Margin = New-Object System.Windows.Forms.Padding(8, 0, 0, 0); $script:btnNext.Enabled = $false
$pnlNext.Controls.Add($script:rtbNext, 0, 0); $pnlNext.Controls.Add($script:btnNext, 1, 0)
$main.Controls.Add($pnlNext, 0, 1)

function New-Row([string] $Title) {
    $f = New-Object System.Windows.Forms.FlowLayoutPanel
    $f.Dock = 'Fill'; $f.AutoSize = $true; $f.AutoSizeMode = 'GrowAndShrink'; $f.WrapContents = $true; $f.Margin = New-Object System.Windows.Forms.Padding(0, 6, 0, 0)
    $l = New-Object System.Windows.Forms.Label; $l.Text = $Title; $l.AutoSize = $true; $l.Padding = New-Object System.Windows.Forms.Padding(0, 8, 8, 0); $l.Font = $boldFont
    $f.Controls.Add($l); return $f
}
function Add-Btn($Row, [string] $Text, [scriptblock] $OnClick, [bool] $Bold = $false, [int] $MinWidth = 120) {
    $b = New-Object System.Windows.Forms.Button
    $b.Text = $Text; $b.AutoSize = $true; $b.AutoSizeMode = 'GrowAndShrink'; $b.MinimumSize = New-Object System.Drawing.Size($MinWidth, 32); $b.Padding = New-Object System.Windows.Forms.Padding(6, 0, 6, 0); $b.UseMnemonic = $false
    if ($Bold) { $b.Font = $boldFont }
    $b.Add_Click($OnClick); $Row.Controls.Add($b)
    return $b
}

# ---- các việc bấm nút (mỗi nút chọn việc theo trạng thái hiện tại $script:Ui) ----
function Invoke-InstallClick {
    $port = [int] $script:nudPort.Value
    $prod = $script:chkProd.Checked
    if ($prod) {
        if (-not (Confirm-Box "Chế độ production sẽ: đặt APP_ENV=production, APP_DEBUG=false, tạo tác vụ tự chạy cùng Windows và cài lịch nền.`nTiếp tục với cổng $port ?")) { return }
    }
    $flag = if ($prod) { '$true' } else { '$false' }
    Start-Action "Cài / cập nhật web (cổng $port)" "Invoke-InstallWeb -Port $port -Production $flag"
}
function Copy-PhoneLink {
    $s = Get-QlbhState; $ip = @($script:Sync.Ips) | Select-Object -First 1
    if ($s -and $ip) {
        $u = "http://${ip}:$($s.port)/huong-dan.html"
        [System.Windows.Forms.Clipboard]::SetText($u)
        Log "Đã chép: $u" 'DarkGreen'
        Log '  Trên điện thoại (cùng Wi-Fi): dán link vào trình duyệt, tải và cài chứng chỉ theo hướng dẫn, rồi vào https://' 'Black'
        Log '  iPhone: Cài đặt > Đã tải về hồ sơ > Cài đặt; rồi Cài đặt chung > Giới thiệu > Cài đặt tin cậy chứng nhận > bật.' 'Gray'
        Log '  Android: Cài đặt > Bảo mật > Cài chứng chỉ > Chứng chỉ CA, chọn rootCA.crt vừa tải.' 'Gray'
    } else { Log 'Chưa có cấu hình web hoặc chưa dò được IP.' 'Firebrick' }
}
function Open-Browser([string] $Path = '/') {
    $s = Get-QlbhState
    if ($s) { Start-Process ("http://127.0.0.1:$($s.port)" + $Path) } else { Log 'Chưa cài web.' 'Firebrick' }
}
function Click-Web {
    switch ($script:Ui.Web) {
        'install' { Invoke-InstallClick }
        'start' { Start-Action 'Chạy web' 'Invoke-StartWeb' }
        'stop' { Start-Action 'Dừng web' 'Invoke-StopWeb' }
        'conflict' { if (Confirm-Box 'Tắt chương trình đang chiếm cổng web (Apache/nginx của Laragon, IIS ...)?' 'Warning') { Start-Action 'Giải phóng cổng web' 'Release-WebPort' } }
    }
}
function Click-MySql {
    switch ($script:Ui.MySql) {
        'install' { Start-Action 'Cài MySQL' 'Invoke-InstallMySql' }
        'start' { Start-Action 'Bật MySQL' "Invoke-MySql 'start'" }
        'stop' { if (Confirm-Box 'Dừng MySQL sẽ làm cửa hàng không bán hàng được. Chắc chắn?' 'Warning') { Start-Action 'Dừng MySQL' "Invoke-MySql 'stop'" } }
    }
}
function Click-Https {
    switch ($script:Ui.Https) {
        'enable' { Start-Action 'Bật HTTPS' 'Enable-Https' }
        'update' { Start-Action 'Cập nhật HTTPS' 'Enable-Https' }
        'export' { Start-Action 'Xuất chứng chỉ' 'Export-Cert' }
        'share' { Copy-PhoneLink }
    }
}
function Click-Camera {
    switch ($script:Ui.Camera) {
        'install' { Start-Action 'Cài Camera AI' 'Invoke-InstallCamera' }
        'start' { Start-Action 'Chạy Camera AI' "Invoke-CameraAction 'Start'" }
        'stop' { if (Confirm-Box 'Dừng Camera AI? Nếu nhận diện vẫn bật trong Cài đặt, hệ thống có thể tự bật lại.') { Start-Action 'Dừng Camera AI' "Invoke-CameraAction 'Stop'" } }
        'settings' {
            Open-Browser '/settings'
            Log 'Đã mở QLBH > Cài đặt. Vào mục Camera: bật "Nhận diện khuôn mặt" và "Camera cửa", thêm camera RTSP, bấm Lưu - dịch vụ Camera AI sẽ tự chạy.' 'Black'
        }
    }
}
function Click-Log {
    if ($script:Ui -and $script:Ui.Log -eq 'view') { Start-Action 'Đọc lỗi mới nhất' 'Show-LastError' }
    else { $p = Join-Path $script:Root 'storage\logs\laravel.log'; if (Test-Path -LiteralPath $p) { Start-Process notepad.exe $p } else { Log 'Chưa có laravel.log (chưa có lỗi nào được ghi).' 'DarkGreen' } }
}
function Click-Next {
    if (-not $script:Next) { return }
    switch ($script:Next.Action) {
        'install-web' { Invoke-InstallClick }
        'doctor' { Start-Action 'Kiểm tra & tự sửa lỗi' 'Invoke-Doctor' }
        'start-web' { Start-Action 'Chạy web' 'Invoke-StartWeb' }
        'start-mysql' { Start-Action 'Bật MySQL' "Invoke-MySql 'start'" }
        'enable-https' { Start-Action 'Bật / cập nhật HTTPS' 'Enable-Https' }
        'export-cert' { Start-Action 'Xuất chứng chỉ' 'Export-Cert' }
        'release-port' { Click-Web }
    }
}

# Hàng điều khiển: mỗi nút đổi chữ + việc theo trạng thái
$rowCtl = New-Row 'Điều khiển:'
$script:btnWeb = Add-Btn $rowCtl 'Web' { Click-Web } $true 150
$script:btnMySql = Add-Btn $rowCtl 'MySQL' { Click-MySql } $true 150
$script:btnHttps = Add-Btn $rowCtl 'HTTPS' { Click-Https } $true 190
$script:btnCamera = Add-Btn $rowCtl 'Camera AI' { Click-Camera } $true 170
$script:btnOpen = Add-Btn $rowCtl 'Mở trang web' { Open-Browser '/' } $false 110
$main.Controls.Add($rowCtl, 0, 2)

# Hàng công cụ
$rowTools = New-Row 'Công cụ:'
$script:btnDoctor = Add-Btn $rowTools 'Kiểm tra & tự sửa lỗi' { Start-Action 'Kiểm tra & tự sửa lỗi' 'Invoke-Doctor' } $true 190
$script:btnLog = Add-Btn $rowTools 'Mở laravel.log' { Click-Log } $false 170
$script:btnMaint = Add-Btn $rowTools 'Bảo trì  ▾' { $script:menuMaint.Show($script:btnMaint, 0, $script:btnMaint.Height) } $false 110
$main.Controls.Add($rowTools, 0, 3)

# Menu Bảo trì (các việc ít dùng, gom vào một chỗ)
$script:menuMaint = New-Object System.Windows.Forms.ContextMenuStrip
[void] $script:menuMaint.Items.Add('Khởi động lại web', $null, { Start-Action 'Khởi động lại web' 'Invoke-RestartWeb' })
[void] $script:menuMaint.Items.Add('Khởi động lại tác vụ nền', $null, { Start-Action 'Khởi động lại tác vụ nền' 'Restart-BgTasks' })
[void] $script:menuMaint.Items.Add('-')
[void] $script:menuMaint.Items.Add('Xóa cache', $null, { Start-Action 'Xóa cache' "Invoke-ArtisanAction 'optimize:clear'" })
[void] $script:menuMaint.Items.Add('Migrate (cập nhật cấu trúc CSDL)', $null, { if (Confirm-Box 'Chạy migrate sẽ cập nhật cấu trúc CSDL. Nên sao lưu trước. Tiếp tục?') { Start-Action 'Migrate' "Invoke-ArtisanAction 'migrate','--force','--no-interaction'" } })
[void] $script:menuMaint.Items.Add('Sửa / cài lại MySQL (giữ dữ liệu)', $null, { Start-Action 'Sửa / cài lại MySQL' 'Invoke-RepairMySql' })
[void] $script:menuMaint.Items.Add('-')
[void] $script:menuMaint.Items.Add('Cài lại thư viện PHP (composer)', $null, { Start-Action 'Cài lại thư viện PHP' 'Invoke-ReinstallVendor' })
[void] $script:menuMaint.Items.Add('Build lại giao diện (Node.js + npm)', $null, { Start-Action 'Build lại giao diện' 'Invoke-RebuildFrontend' })
[void] $script:menuMaint.Items.Add('-')
[void] $script:menuMaint.Items.Add('Xuất lại chứng chỉ cho điện thoại', $null, { Start-Action 'Xuất chứng chỉ' 'Export-Cert' })
[void] $script:menuMaint.Items.Add('Tin cậy chứng chỉ trên máy chủ này', $null, { Start-Action 'Tin cậy chứng chỉ' 'Trust-Local' })
[void] $script:menuMaint.Items.Add('Mở cổng tường lửa', $null, { Start-Action 'Mở tường lửa' 'Open-Firewall; Request-Refresh' })
[void] $script:menuMaint.Items.Add('-')
[void] $script:menuMaint.Items.Add('Gỡ tác vụ camera cũ (Camera Stack)', $null, { if (Confirm-Box "Gỡ tác vụ cũ 'QLBH Camera Stack'? Chỉ nên gỡ nếu bạn không dùng Docker cho camera.") { Start-Action 'Gỡ tác vụ camera cũ' 'Remove-LegacyCameraStack' } })
[void] $script:menuMaint.Items.Add('Mở thư mục QLBH', $null, { Start-Process explorer.exe $script:Root })
[void] $script:menuMaint.Items.Add('Mở laravel.log', $null, { $p = Join-Path $script:Root 'storage\logs\laravel.log'; if (Test-Path -LiteralPath $p) { Start-Process notepad.exe $p } else { Log 'Chưa có laravel.log.' 'Gray' } })
[void] $script:menuMaint.Items.Add('Làm mới trạng thái', $null, { $script:Sync.ClearCache = $true; $script:Sync.Refresh = $true; Log 'Đang làm mới trạng thái ...' 'Gray' })

# Hàng cài đặt web
$rowInstall = New-Row 'Cài đặt web:'
$lblPort = New-Object System.Windows.Forms.Label; $lblPort.Text = 'Cổng HTTP'; $lblPort.AutoSize = $true; $lblPort.Padding = New-Object System.Windows.Forms.Padding(0, 8, 0, 0)
$script:nudPort = New-Object System.Windows.Forms.NumericUpDown; $script:nudPort.Minimum = 1; $script:nudPort.Maximum = 65535; $script:nudPort.Value = 8080; $script:nudPort.Width = 70
$script:chkProd = New-Object System.Windows.Forms.CheckBox; $script:chkProd.Text = 'Chạy thật (production, tự chạy cùng Windows, thường cổng 80)'; $script:chkProd.AutoSize = $true; $script:chkProd.Padding = New-Object System.Windows.Forms.Padding(0, 4, 0, 0)
$script:chkProd.Add_CheckedChanged({ if ($script:chkProd.Checked -and $script:nudPort.Value -eq 8080) { $script:nudPort.Value = 80 } elseif (-not $script:chkProd.Checked -and $script:nudPort.Value -eq 80) { $script:nudPort.Value = 8080 } })
$rowInstall.Controls.AddRange(@($lblPort, $script:nudPort, $script:chkProd))
$script:btnInstall = Add-Btn $rowInstall 'Cài web (FrankenPHP)' { Invoke-InstallClick } $false 190
$main.Controls.Add($rowInstall, 0, 4)
$script:btnNext.Add_Click({ Click-Next })

$script:rtb = New-Object System.Windows.Forms.RichTextBox
$script:rtb.Dock = 'Fill'; $script:rtb.ReadOnly = $true; $script:rtb.HideSelection = $false; $script:rtb.BackColor = [System.Drawing.Color]::White; $script:rtb.Font = New-Object System.Drawing.Font('Consolas', 9.5); $script:rtb.Margin = New-Object System.Windows.Forms.Padding(0, 8, 0, 0)
$main.Controls.Add($script:rtb, 0, 5)
$script:lblBusy = New-Object System.Windows.Forms.Label; $script:lblBusy.Text = 'Sẵn sàng'; $script:lblBusy.AutoSize = $true; $script:lblBusy.ForeColor = [System.Drawing.Color]::DimGray
$main.Controls.Add($script:lblBusy, 0, 6)

# ---- đổi chữ và bật/tắt nút theo trạng thái ----
function Update-StateButtons {
    $u = $script:Ui
    $idle = -not $script:Busy
    if (-not $u) {
        foreach ($b in @($script:btnWeb, $script:btnMySql, $script:btnHttps, $script:btnCamera, $script:btnOpen, $script:btnNext, $script:btnInstall)) { $b.Enabled = $false }
        $script:btnDoctor.Enabled = $idle
        return
    }
    $script:btnWeb.Text = switch ($u.Web) { 'install' { '⚙  Cài web' } 'start' { '▶  Chạy web' } 'stop' { '■  Dừng web' } 'conflict' { '⚠  Giải phóng cổng web' } default { 'Web' } }
    $script:btnMySql.Text = switch ($u.MySql) { 'install' { '⚙  Cài MySQL' } 'start' { '▶  Bật MySQL' } 'stop' { '■  Dừng MySQL' } default { 'MySQL' } }
    $script:btnHttps.Text = switch ($u.Https) { 'enable' { '↑  Bật HTTPS' } 'update' { '↻  Cập nhật HTTPS' } 'export' { '↑  Xuất chứng chỉ' } 'share' { '⧉  Chép link điện thoại' } default { 'HTTPS' } }
    $script:btnCamera.Text = switch ($u.Camera) { 'install' { '⚙  Cài Camera AI' } 'start' { '▶  Chạy Camera AI' } 'stop' { '■  Dừng Camera AI' } 'settings' { '⚙  Bật trong Cài đặt' } default { 'Camera AI' } }
    $script:btnLog.Text = if ($u.Log -eq 'view') { "⚠  Xem lỗi mới nhất ($($u.ErrCount))" } else { 'Mở laravel.log' }
    $script:btnInstall.Text = if ($u.HasState) { 'Áp dụng cổng / cập nhật FrankenPHP' } else { 'Cài web (FrankenPHP)' }
    $script:btnWeb.Enabled = $idle
    $script:btnMySql.Enabled = $idle
    # "Chép link điện thoại" và "Bật trong Cài đặt" không chạy việc nền nên dùng được cả khi đang bận
    $script:btnHttps.Enabled = $u.HasState -and ($idle -or $u.Https -eq 'share')
    $script:btnCamera.Enabled = ($u.Camera -ne 'none') -and ($idle -or $u.Camera -eq 'settings')
    $script:btnOpen.Enabled = [bool] $u.WebOpen
    $script:btnDoctor.Enabled = $idle
    $script:btnLog.Enabled = ($idle -or $u.Log -ne 'view')
    $script:btnInstall.Enabled = $idle
    $script:btnNext.Enabled = $idle -and $script:Next -and ($script:Next.Action -ne 'none')
}
function Set-NextBanner($n) {
    if (-not $n) { return }
    $key = [string] $n.Title + '|' + [string] $n.Steps + '|' + [string] $n.Action
    if ($key -eq $script:LastNext) { return }
    $script:LastNext = $key
    $r = $script:rtbNext
    $r.Clear()
    if ($n.Level -eq 'ok') { $r.BackColor = [System.Drawing.Color]::FromArgb(232, 245, 233); $mark = '✓  ' } else { $r.BackColor = [System.Drawing.Color]::FromArgb(255, 248, 225); $mark = '➜  ' }
    $r.SelectionFont = $boldFont
    $r.AppendText($mark + $n.Title + "`r`n")
    $r.SelectionFont = $form.Font
    $r.AppendText([string] $n.Steps)
    $r.SelectionStart = 0; $r.ScrollToCaret()
}

# ---------- khay hệ thống ----------
$script:notify = New-Object System.Windows.Forms.NotifyIcon
$script:notify.Icon = $form.Icon; $script:notify.Text = 'QLBH Server Manager'; $script:notify.Visible = $true
function Show-Main { $form.Show(); $form.WindowState = 'Normal'; $form.ShowInTaskbar = $true; $form.Activate() }
function Exit-App { $script:Quit = $true; $script:notify.Visible = $false; $form.Close() }
$menu = New-Object System.Windows.Forms.ContextMenuStrip
[void] $menu.Items.Add('Mở cửa sổ QLBH Manager', $null, { Show-Main })
[void] $menu.Items.Add('Mở trang web', $null, { Open-Browser '/' })
[void] $menu.Items.Add('Khởi động lại web', $null, { Start-Action 'Khởi động lại web' 'Invoke-RestartWeb' })
[void] $menu.Items.Add('-')
[void] $menu.Items.Add('Thoát (web vẫn chạy)', $null, { Exit-App })
$script:notify.ContextMenuStrip = $menu
$script:notify.Add_DoubleClick({ Show-Main })

function Hide-ToTray {
    $form.Hide()
    if (-not $script:BalloonShown) { $script:BalloonShown = $true; $script:notify.ShowBalloonTip(3000, 'QLBH Manager', 'Đang chạy ở khay hệ thống. Bấm đúp biểu tượng để mở lại; chuột phải > Thoát để đóng hẳn. Web vẫn chạy bình thường.', 'Info') }
}
$form.Add_Resize({ if ($form.WindowState -eq 'Minimized') { Hide-ToTray } })
$form.Add_FormClosing({ param($s, $e) if (-not $script:Quit -and $e.CloseReason -eq 'UserClosing') { $e.Cancel = $true; Hide-ToTray } })

# ---------- vòng lặp giao diện (nhẹ: chỉ đọc kết quả từ luồng nền) ----------
$uiTimer = New-Object System.Windows.Forms.Timer; $uiTimer.Interval = 250
$uiTimer.Add_Tick({
    try {
        $item = $null; $n = 0
        while ($n -lt 200 -and $script:LogQueue.TryDequeue([ref] $item)) {
            $n++
            $script:rtb.SelectionStart = $script:rtb.TextLength
            $script:rtb.SelectionColor = [System.Drawing.Color]::FromName($item.Color)
            $script:rtb.AppendText(('{0}  {1}{2}' -f $item.Time.ToString('HH:mm:ss'), $item.Text, "`r`n"))
        }
        if ($n -gt 0) { $script:rtb.ScrollToCaret() }
        if ($script:Current -and $script:Current.Handle.IsCompleted) { Complete-Action }
        $st = $script:Sync.Status
        if ($st -and $st.Stamp -ne $script:LastStamp) {
            $script:LastStamp = $st.Stamp
            foreach ($k in $st.Rows.Keys) { if ($script:dots.ContainsKey($k)) { $script:dots[$k].ForeColor = [System.Drawing.Color]::FromName($st.Rows[$k][0]); $script:texts[$k].Text = $st.Rows[$k][1] } }
            if ($script:txtUrls.Text -ne $st.Urls) { $script:txtUrls.Text = $st.Urls }
            if ($st.Overall -ne $script:LastOverall) {
                $script:LastOverall = $st.Overall
                $icon = New-DotIcon $st.Overall; $script:notify.Icon = $icon; $form.Icon = $icon
            }
            $tip = $st.Tip; if ($tip.Length -gt 60) { $tip = $tip.Substring(0, 60) }
            $script:notify.Text = $tip
            $script:Ui = $st.Ui; $script:Next = $st.Next
            Set-NextBanner $st.Next
            Update-StateButtons
        }
    } catch { }
})
$form.Add_Shown({
    if (-not (Test-QlbhAdmin)) { $form.Text += '  (quyền thường - một số nút cần Administrator, hãy mở bằng QLBH-Manager.bat)' }
    $s = Get-QlbhState; if ($s) { $script:nudPort.Value = [int] $s.port }
    Update-StateButtons
    Log 'QLBH Server Manager sẵn sàng. Làm theo khung "Bước tiếp theo" ở trên; các nút Web / MySQL / HTTPS / Camera AI tự đổi chức năng theo trạng thái. Thu nhỏ hoặc đóng cửa sổ sẽ chuyển xuống khay hệ thống.' 'Black'
    $script:StatusWorker = New-Worker 'while ($Sync.Run) { try { $Sync.Status = Get-StatusSnapshot } catch { $m = $_.Exception.Message; if ($m -ne $script:LastStatusErr) { $script:LastStatusErr = $m; Log (''Lỗi cập nhật trạng thái: '' + $m) ''Firebrick'' } }; for ($i = 0; $i -lt 20 -and $Sync.Run -and -not $Sync.Refresh; $i++) { Start-Sleep -Milliseconds 250 }; $Sync.Refresh = $false }'
    $uiTimer.Start()
})
$form.Add_FormClosed({
    $uiTimer.Stop(); $script:Sync.Run = $false
    try { $script:notify.Visible = $false; $script:notify.Dispose() } catch { }
    try { $script:Mutex.ReleaseMutex() } catch { }
})
try { [System.Windows.Forms.Application]::Run($form) }
catch { [void][System.Windows.Forms.MessageBox]::Show("QLBH Manager gặp lỗi:`n$($_.Exception.Message)", 'QLBH', 'OK', 'Error') }
