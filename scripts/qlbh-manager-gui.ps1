<#
.SYNOPSIS
    QLBH Server Manager - cửa sổ có nút bấm (co giãn theo màn hình, thu xuống khay hệ thống).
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
$script:Sync = [hashtable]::Synchronized(@{ Run = $true; Refresh = $false; Status = $null; Ips = @(); AppUrlProposal = $null })
. (Join-Path $PSScriptRoot 'qlbh-manager-core.ps1')
$script:Busy = $false; $script:Current = $null; $script:Quit = $false; $script:LastStamp = ''; $script:BalloonShown = $false
$script:ActionButtons = New-Object System.Collections.ArrayList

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
    foreach ($b in $script:ActionButtons) { $b.Enabled = -not $Value }
    $script:form.UseWaitCursor = $Value
    $script:lblBusy.Text = if ($Value) { "Đang xử lý: $Title ..." } else { 'Sẵn sàng' }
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
$form.Size = New-Object System.Drawing.Size([Math]::Min(960, $wa.Width - 40), [Math]::Min(780, $wa.Height - 40))
$form.Location = New-Object System.Drawing.Point(($wa.Left + [int](($wa.Width - $form.Width) / 2)), ($wa.Top + [int](($wa.Height - $form.Height) / 2)))
$form.MinimumSize = New-Object System.Drawing.Size([Math]::Min(600, $wa.Width - 20), [Math]::Min(520, $wa.Height - 20))
$form.Icon = New-DotIcon 'Gray'

$main = New-Object System.Windows.Forms.TableLayoutPanel
$main.Dock = 'Fill'; $main.ColumnCount = 1; $main.RowCount = 7; $main.Padding = New-Object System.Windows.Forms.Padding(8)
[void] $main.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Percent', 100)))
for ($i = 0; $i -lt 5; $i++) { [void] $main.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('AutoSize'))) }
[void] $main.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Percent', 100)))
[void] $main.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('AutoSize')))
$form.Controls.Add($main)

# Trạng thái
$status = New-Object System.Windows.Forms.TableLayoutPanel
$status.Dock = 'Fill'; $status.AutoSize = $true; $status.ColumnCount = 3; $status.RowCount = 5
[void] $status.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Absolute', 26)))
[void] $status.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Absolute', 130)))
[void] $status.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Percent', 100)))
$script:dots = @{}; $script:texts = @{}
$names = @(@('web', 'Web (FrankenPHP)'), @('https', 'HTTPS LAN'), @('mysql', 'MySQL'), @('tasks', 'Tác vụ nền'))
for ($i = 0; $i -lt $names.Count; $i++) {
    [void] $status.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute', 26)))
    $dot = New-Object System.Windows.Forms.Label; $dot.Text = '●'; $dot.ForeColor = [System.Drawing.Color]::Gray; $dot.Dock = 'Fill'; $dot.TextAlign = 'MiddleCenter'
    $cap = New-Object System.Windows.Forms.Label; $cap.Text = $names[$i][1]; $cap.Dock = 'Fill'; $cap.TextAlign = 'MiddleLeft'; $cap.Font = New-Object System.Drawing.Font('Segoe UI', 9, [System.Drawing.FontStyle]::Bold)
    $txt = New-Object System.Windows.Forms.Label; $txt.Text = 'Đang kiểm tra ...'; $txt.Dock = 'Fill'; $txt.TextAlign = 'MiddleLeft'; $txt.AutoEllipsis = $true
    $status.Controls.Add($dot, 0, $i); $status.Controls.Add($cap, 1, $i); $status.Controls.Add($txt, 2, $i)
    $script:dots[$names[$i][0]] = $dot; $script:texts[$names[$i][0]] = $txt
}
[void] $status.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute', 64)))
$capUrl = New-Object System.Windows.Forms.Label; $capUrl.Text = 'Địa chỉ truy cập'; $capUrl.Dock = 'Fill'; $capUrl.TextAlign = 'TopLeft'; $capUrl.Font = New-Object System.Drawing.Font('Segoe UI', 9, [System.Drawing.FontStyle]::Bold)
$script:txtUrls = New-Object System.Windows.Forms.TextBox; $script:txtUrls.Multiline = $true; $script:txtUrls.ReadOnly = $true; $script:txtUrls.Dock = 'Fill'; $script:txtUrls.ScrollBars = 'Vertical'
$status.Controls.Add($capUrl, 1, 4); $status.Controls.Add($script:txtUrls, 2, 4)
$main.Controls.Add($status, 0, 0)

function New-Row([string] $Title) {
    $f = New-Object System.Windows.Forms.FlowLayoutPanel
    $f.Dock = 'Fill'; $f.AutoSize = $true; $f.AutoSizeMode = 'GrowAndShrink'; $f.WrapContents = $true; $f.Margin = New-Object System.Windows.Forms.Padding(0, 4, 0, 0)
    $l = New-Object System.Windows.Forms.Label; $l.Text = $Title; $l.AutoSize = $true; $l.Padding = New-Object System.Windows.Forms.Padding(0, 8, 8, 0); $l.Font = New-Object System.Drawing.Font('Segoe UI', 9, [System.Drawing.FontStyle]::Bold)
    $f.Controls.Add($l); return $f
}
function Add-Btn($Row, [string] $Text, [scriptblock] $OnClick, [bool] $Bold = $false, [bool] $IsAction = $true) {
    $b = New-Object System.Windows.Forms.Button
    $b.Text = $Text; $b.AutoSize = $true; $b.AutoSizeMode = 'GrowAndShrink'; $b.MinimumSize = New-Object System.Drawing.Size(96, 30); $b.Padding = New-Object System.Windows.Forms.Padding(6, 0, 6, 0); $b.UseMnemonic = $false
    if ($Bold) { $b.Font = New-Object System.Drawing.Font('Segoe UI', 9, [System.Drawing.FontStyle]::Bold) }
    $b.Add_Click($OnClick); $Row.Controls.Add($b)
    if ($IsAction) { [void] $script:ActionButtons.Add($b) }
    return $b
}

$rowWeb = New-Row 'Web:'
[void](Add-Btn $rowWeb 'Khởi động' { Start-Action 'Khởi động web' 'Invoke-StartWeb' })
[void](Add-Btn $rowWeb 'Dừng' { Start-Action 'Dừng web' 'Invoke-StopWeb' })
[void](Add-Btn $rowWeb 'Khởi động lại' { Start-Action 'Khởi động lại web' 'Invoke-RestartWeb' })
[void](Add-Btn $rowWeb 'Mở trang web' { $s = Get-QlbhState; if ($s) { Start-Process "http://127.0.0.1:$($s.port)/" } } $false $false)
$lblDb = New-Object System.Windows.Forms.Label; $lblDb.Text = 'MySQL / nền:'; $lblDb.AutoSize = $true; $lblDb.Padding = New-Object System.Windows.Forms.Padding(16, 8, 8, 0); $lblDb.Font = New-Object System.Drawing.Font('Segoe UI', 9, [System.Drawing.FontStyle]::Bold); $rowWeb.Controls.Add($lblDb)
[void](Add-Btn $rowWeb 'Bật MySQL' { Start-Action 'Bật MySQL' "Invoke-MySql 'start'" })
[void](Add-Btn $rowWeb 'Dừng MySQL' { if ([System.Windows.Forms.MessageBox]::Show('Dừng MySQL sẽ làm cửa hàng không bán hàng được. Chắc chắn?', 'QLBH', 'YesNo', 'Warning') -eq 'Yes') { Start-Action 'Dừng MySQL' "Invoke-MySql 'stop'" } })
[void](Add-Btn $rowWeb 'Khởi động lại tác vụ nền' { Start-Action 'Khởi động lại tác vụ nền' 'Restart-BgTasks' })
$main.Controls.Add($rowWeb, 0, 1)

$rowHttps = New-Row 'HTTPS điện thoại / camera:'
[void](Add-Btn $rowHttps 'Bật / cập nhật HTTPS' { Start-Action 'Bật / cập nhật HTTPS' 'Enable-Https' } $true)
[void](Add-Btn $rowHttps 'Xuất chứng chỉ' { Start-Action 'Xuất chứng chỉ' 'Export-Cert' })
[void](Add-Btn $rowHttps 'Tin cậy trên máy này' { Start-Action 'Tin cậy chứng chỉ' 'Trust-Local' })
[void](Add-Btn $rowHttps 'Mở cổng tường lửa' { Start-Action 'Mở tường lửa' 'Open-Firewall; Request-Refresh' })
[void](Add-Btn $rowHttps 'Chép link điện thoại' {
    $s = Get-QlbhState; $ip = @($script:Sync.Ips) | Select-Object -First 1
    if ($s -and $ip) { $u = "http://${ip}:$($s.port)/huong-dan.html"; [System.Windows.Forms.Clipboard]::SetText($u); Log "Đã chép: $u (mở trên điện thoại để cài chứng chỉ)" 'DarkGreen' } else { Log 'Chưa có cấu hình hoặc chưa dò được IP.' 'Firebrick' } } $false $false)
$main.Controls.Add($rowHttps, 0, 2)

$rowTools = New-Row 'Công cụ:'
[void](Add-Btn $rowTools 'Kiểm tra & tự sửa lỗi' { Start-Action 'Kiểm tra & tự sửa lỗi' 'Invoke-Doctor' } $true)
[void](Add-Btn $rowTools 'Xem lỗi mới nhất' { Start-Action 'Đọc lỗi mới nhất' 'Show-LastError' })
[void](Add-Btn $rowTools 'Mở laravel.log' { $p = Join-Path $script:Root 'storage\logs\laravel.log'; if (Test-Path $p) { Start-Process notepad.exe $p } else { Log 'Chưa có laravel.log.' 'Gray' } } $false $false)
[void](Add-Btn $rowTools 'Xóa cache' { Start-Action 'Xóa cache' "Invoke-ArtisanAction 'optimize:clear'" })
[void](Add-Btn $rowTools 'Migrate' { if ([System.Windows.Forms.MessageBox]::Show('Chạy migrate sẽ cập nhật cấu trúc CSDL. Nên sao lưu trước. Tiếp tục?', 'QLBH', 'YesNo', 'Question') -eq 'Yes') { Start-Action 'Migrate' "Invoke-ArtisanAction 'migrate','--force','--no-interaction'" } })
[void](Add-Btn $rowTools 'Làm mới' { $script:Sync.Refresh = $true; Log 'Đang làm mới trạng thái ...' 'Gray' } $false $false)
$main.Controls.Add($rowTools, 0, 3)

$rowInstall = New-Row 'Cài đặt:'
$lblPort = New-Object System.Windows.Forms.Label; $lblPort.Text = 'Cổng HTTP'; $lblPort.AutoSize = $true; $lblPort.Padding = New-Object System.Windows.Forms.Padding(0, 8, 0, 0)
$script:nudPort = New-Object System.Windows.Forms.NumericUpDown; $script:nudPort.Minimum = 1; $script:nudPort.Maximum = 65535; $script:nudPort.Value = 8080; $script:nudPort.Width = 70
$script:chkProd = New-Object System.Windows.Forms.CheckBox; $script:chkProd.Text = 'Chạy thật (production, tự chạy cùng Windows, thường cổng 80)'; $script:chkProd.AutoSize = $true; $script:chkProd.Padding = New-Object System.Windows.Forms.Padding(0, 4, 0, 0)
$script:chkProd.Add_CheckedChanged({ if ($script:chkProd.Checked -and $script:nudPort.Value -eq 8080) { $script:nudPort.Value = 80 } elseif (-not $script:chkProd.Checked -and $script:nudPort.Value -eq 80) { $script:nudPort.Value = 8080 } })
$rowInstall.Controls.AddRange(@($lblPort, $script:nudPort, $script:chkProd))
[void](Add-Btn $rowInstall 'Cài / cập nhật FrankenPHP' {
    $port = [int] $script:nudPort.Value
    $cmd = "& '$($script:Root)\scripts\install-windows-frankenphp.ps1' -Port $port"
    if ($script:chkProd.Checked) {
        if ([System.Windows.Forms.MessageBox]::Show("Chế độ production sẽ: đặt APP_ENV=production, APP_DEBUG=false, tạo tác vụ tự chạy cùng Windows và cài lịch nền.`nTiếp tục với cổng $port ?", 'QLBH', 'YesNo', 'Question') -ne 'Yes') { return }
        $cmd += ' -InstallStartupTask -Production'
    }
    Log "Mở cửa sổ cài đặt FrankenPHP (cổng $port). Xong thì quay lại đây bấm Làm mới." 'Black'
    Start-Process powershell.exe -ArgumentList ('-NoProfile -ExecutionPolicy Bypass -Command "' + $cmd + "; Read-Host 'Nhan Enter de dong'" + '"') -Verb RunAs
} $false $false)
$main.Controls.Add($rowInstall, 0, 4)

$script:rtb = New-Object System.Windows.Forms.RichTextBox
$script:rtb.Dock = 'Fill'; $script:rtb.ReadOnly = $true; $script:rtb.HideSelection = $false; $script:rtb.BackColor = [System.Drawing.Color]::White; $script:rtb.Font = New-Object System.Drawing.Font('Consolas', 9.5); $script:rtb.Margin = New-Object System.Windows.Forms.Padding(0, 8, 0, 0)
$main.Controls.Add($script:rtb, 0, 5)
$script:lblBusy = New-Object System.Windows.Forms.Label; $script:lblBusy.Text = 'Sẵn sàng'; $script:lblBusy.AutoSize = $true; $script:lblBusy.ForeColor = [System.Drawing.Color]::DimGray
$main.Controls.Add($script:lblBusy, 0, 6)

# ---------- khay hệ thống ----------
$script:notify = New-Object System.Windows.Forms.NotifyIcon
$script:notify.Icon = $form.Icon; $script:notify.Text = 'QLBH Server Manager'; $script:notify.Visible = $true
function Show-Main { $form.Show(); $form.WindowState = 'Normal'; $form.ShowInTaskbar = $true; $form.Activate() }
function Exit-App { $script:Quit = $true; $script:notify.Visible = $false; $form.Close() }
$menu = New-Object System.Windows.Forms.ContextMenuStrip
[void] $menu.Items.Add('Mở cửa sổ QLBH Manager', $null, { Show-Main })
[void] $menu.Items.Add('Mở trang web', $null, { $s = Get-QlbhState; if ($s) { Start-Process "http://127.0.0.1:$($s.port)/" } })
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
            foreach ($k in $st.Rows.Keys) { $script:dots[$k].ForeColor = [System.Drawing.Color]::FromName($st.Rows[$k][0]); $script:texts[$k].Text = $st.Rows[$k][1] }
            if ($script:txtUrls.Text -ne $st.Urls) { $script:txtUrls.Text = $st.Urls }
            if ($st.Overall -ne $script:LastOverall) {
                $script:LastOverall = $st.Overall
                $icon = New-DotIcon $st.Overall; $script:notify.Icon = $icon; $form.Icon = $icon
            }
            $tip = $st.Tip; if ($tip.Length -gt 60) { $tip = $tip.Substring(0, 60) }
            $script:notify.Text = $tip
        }
    } catch { }
})
$form.Add_Shown({
    if (-not (Test-QlbhAdmin)) { $form.Text += '  (quyền thường - một số nút cần Administrator, hãy mở bằng QLBH-Manager.bat)' }
    $s = Get-QlbhState; if ($s) { $script:nudPort.Value = [int] $s.port }
    Log 'QLBH Server Manager sẵn sàng. Bấm "Kiểm tra & tự sửa lỗi" để rà soát toàn bộ. Thu nhỏ hoặc đóng cửa sổ sẽ chuyển xuống khay hệ thống.' 'Black'
    $script:StatusWorker = New-Worker 'while ($Sync.Run) { try { $Sync.Status = Get-StatusSnapshot } catch { }; for ($i = 0; $i -lt 20 -and $Sync.Run -and -not $Sync.Refresh; $i++) { Start-Sleep -Milliseconds 250 }; $Sync.Refresh = $false }'
    $uiTimer.Start()
})
$form.Add_FormClosed({
    $uiTimer.Stop(); $script:Sync.Run = $false
    try { $script:notify.Visible = $false; $script:notify.Dispose() } catch { }
    try { $script:Mutex.ReleaseMutex() } catch { }
})
try { [System.Windows.Forms.Application]::Run($form) }
catch { [void][System.Windows.Forms.MessageBox]::Show("QLBH Manager gặp lỗi:`n$($_.Exception.Message)", 'QLBH', 'OK', 'Error') }
