[CmdletBinding()]
param(
    [string] $Repository = '',
    [string] $Branch = 'main',
    [string] $Version = '',
    [bool] $BuildFrontend = $true,
    [bool] $BuildOffline = $true,
    [bool] $IncludeCamera = $true,
    [bool] $WorkspaceDirty = $false
)

Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing
[System.Windows.Forms.Application]::EnableVisualStyles()

$form = New-Object System.Windows.Forms.Form
$form.Text = 'QLBH - Chuẩn bị bản phát hành'
$form.StartPosition = 'CenterScreen'
$form.ClientSize = New-Object System.Drawing.Size(680, 610)
$form.MinimumSize = New-Object System.Drawing.Size(680, 610)
$form.MaximumSize = New-Object System.Drawing.Size(680, 610)
$form.FormBorderStyle = 'FixedDialog'
$form.MaximizeBox = $false
$form.MinimizeBox = $false
$form.BackColor = [System.Drawing.Color]::FromArgb(246, 248, 251)
$form.Font = New-Object System.Drawing.Font('Segoe UI', 9)

$header = New-Object System.Windows.Forms.Panel
$header.Dock = 'Top'
$header.Height = 102
$header.BackColor = [System.Drawing.Color]::FromArgb(24, 39, 62)
$form.Controls.Add($header)

$title = New-Object System.Windows.Forms.Label
$title.Text = 'Tạo bản phát hành QLBH'
$title.Location = New-Object System.Drawing.Point(28, 18)
$title.Size = New-Object System.Drawing.Size(600, 32)
$title.ForeColor = [System.Drawing.Color]::White
$title.Font = New-Object System.Drawing.Font('Segoe UI Semibold', 17)
$header.Controls.Add($title)

$subtitle = New-Object System.Windows.Forms.Label
$subtitle.Text = 'Khai báo nơi cập nhật và chọn thành phần trước khi đóng gói Windows + Ubuntu.'
$subtitle.Location = New-Object System.Drawing.Point(30, 58)
$subtitle.Size = New-Object System.Drawing.Size(620, 24)
$subtitle.ForeColor = [System.Drawing.Color]::FromArgb(205, 216, 231)
$header.Controls.Add($subtitle)

function Add-FieldLabel([string] $Text, [int] $Top) {
    $label = New-Object System.Windows.Forms.Label
    $label.Text = $Text
    $label.Location = New-Object System.Drawing.Point(30, $Top)
    $label.Size = New-Object System.Drawing.Size(610, 22)
    $label.ForeColor = [System.Drawing.Color]::FromArgb(46, 57, 72)
    $label.Font = New-Object System.Drawing.Font('Segoe UI Semibold', 9)
    $form.Controls.Add($label)
}

function Add-TextBox([int] $Top, [string] $Value) {
    $box = New-Object System.Windows.Forms.TextBox
    $box.Location = New-Object System.Drawing.Point(30, $Top)
    $box.Size = New-Object System.Drawing.Size(610, 28)
    $box.Font = New-Object System.Drawing.Font('Segoe UI', 10)
    $box.Text = $Value
    $form.Controls.Add($box)
    return $box
}

Add-FieldLabel 'Kho GitHub' 120
$repoBox = Add-TextBox 144 $Repository
$repoHint = New-Object System.Windows.Forms.Label
$repoHint.Text = 'Public: https://github.com/owner/repo  ·  Private: git@github.com:owner/repo.git'
$repoHint.Location = New-Object System.Drawing.Point(32, 174)
$repoHint.Size = New-Object System.Drawing.Size(610, 20)
$repoHint.ForeColor = [System.Drawing.Color]::FromArgb(105, 116, 130)
$form.Controls.Add($repoHint)

Add-FieldLabel 'Nhánh phát hành' 204
$branchBox = Add-TextBox 228 $Branch

Add-FieldLabel 'Phiên bản' 270
$versionBox = Add-TextBox 294 $Version
$versionHint = New-Object System.Windows.Forms.Label
$versionHint.Text = 'Ví dụ: 1.2.0. Để trống để tự lấy từ Git tag hoặc commit hiện tại.'
$versionHint.Location = New-Object System.Drawing.Point(32, 324)
$versionHint.Size = New-Object System.Drawing.Size(610, 20)
$versionHint.ForeColor = [System.Drawing.Color]::FromArgb(105, 116, 130)
$form.Controls.Add($versionHint)

$options = New-Object System.Windows.Forms.GroupBox
$options.Text = 'Thành phần đóng gói'
$options.Location = New-Object System.Drawing.Point(30, 355)
$options.Size = New-Object System.Drawing.Size(610, 112)
$options.ForeColor = [System.Drawing.Color]::FromArgb(46, 57, 72)
$form.Controls.Add($options)

function Add-Check([string] $Text, [int] $Left, [int] $Top, [bool] $Checked, [int] $Width) {
    $check = New-Object System.Windows.Forms.CheckBox
    $check.Text = $Text
    $check.Location = New-Object System.Drawing.Point($Left, $Top)
    $check.Size = New-Object System.Drawing.Size($Width, 25)
    $check.Checked = $Checked
    $check.ForeColor = [System.Drawing.Color]::FromArgb(46, 57, 72)
    $options.Controls.Add($check)
    return $check
}

$frontendCheck = Add-Check 'Build giao diện web mới' 16 24 $BuildFrontend 270
$offlineCheck = Add-Check 'Tạo/cập nhật thư viện cài offline' 16 58 $BuildOffline 300
$cameraCheck = Add-Check 'Đóng gói Camera AI (gói lớn hơn)' 320 24 $IncludeCamera 270

$notice = New-Object System.Windows.Forms.Label
$notice.Text = if ($WorkspaceDirty) {
    'Cảnh báo: mã nguồn đang có thay đổi chưa commit. Gói vẫn tạo được nhưng Manager sẽ không báo cập nhật cho đến khi phát hành từ commit sạch.'
} elseif (-not $Repository) {
    'Chưa nhập URL GitHub: bộ cài vẫn tạo được, nhưng Manager cần cấu hình kho trước khi báo bản mới.'
} else {
    'Kiểm tra lại URL và nhánh. Private repository cần cấp quyền Deploy Key cho từng máy Ubuntu.'
}
$notice.Location = New-Object System.Drawing.Point(32, 477)
$notice.Size = New-Object System.Drawing.Size(610, 38)
$notice.ForeColor = [System.Drawing.Color]::FromArgb(105, 116, 130)
if ($WorkspaceDirty) { $notice.ForeColor = [System.Drawing.Color]::FromArgb(170, 100, 25) }
$form.Controls.Add($notice)

$errorLabel = New-Object System.Windows.Forms.Label
$errorLabel.Location = New-Object System.Drawing.Point(32, 513)
$errorLabel.Size = New-Object System.Drawing.Size(610, 24)
$errorLabel.ForeColor = [System.Drawing.Color]::FromArgb(190, 45, 45)
$form.Controls.Add($errorLabel)

$cancelButton = New-Object System.Windows.Forms.Button
$cancelButton.Text = 'Hủy'
$cancelButton.Location = New-Object System.Drawing.Point(424, 550)
$cancelButton.Size = New-Object System.Drawing.Size(100, 36)
$cancelButton.DialogResult = [System.Windows.Forms.DialogResult]::Cancel
$form.Controls.Add($cancelButton)

$startButton = New-Object System.Windows.Forms.Button
$startButton.Text = 'Bắt đầu đóng gói'
$startButton.Location = New-Object System.Drawing.Point(532, 550)
$startButton.Size = New-Object System.Drawing.Size(108, 36)
$startButton.BackColor = [System.Drawing.Color]::FromArgb(27, 126, 94)
$startButton.ForeColor = [System.Drawing.Color]::White
$startButton.FlatStyle = 'Flat'
$startButton.FlatAppearance.BorderSize = 0
$startButton.DialogResult = [System.Windows.Forms.DialogResult]::None
$form.Controls.Add($startButton)
$form.AcceptButton = $startButton
$form.CancelButton = $cancelButton

$script:ReleaseConfig = $null
$startButton.Add_Click({
    $repo = $repoBox.Text.Trim()
    $branchValue = $branchBox.Text.Trim()
    $versionValue = $versionBox.Text.Trim()
    if ($repo -and $repo -notmatch '^(git@github\.com:[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(?:\.git)?|https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(?:\.git)?)$') {
        $errorLabel.Text = 'URL chưa đúng định dạng. Dùng HTTPS cho kho public hoặc SSH cho kho private.'
        return
    }
    if ($branchValue -notmatch '^[A-Za-z0-9][A-Za-z0-9._/-]*$' -or $branchValue.Contains('..')) {
        $errorLabel.Text = 'Tên nhánh không hợp lệ.'
        return
    }
    if ($versionValue -and $versionValue -notmatch '^[A-Za-z0-9][A-Za-z0-9.+_-]{0,63}$') {
        $errorLabel.Text = 'Phiên bản chỉ được dùng chữ, số, dấu chấm, gạch ngang, gạch dưới hoặc dấu cộng.'
        return
    }
    $script:ReleaseConfig = [pscustomobject]@{
        Repository = $repo
        Branch = $branchValue
        Version = $versionValue
        BuildFrontend = $frontendCheck.Checked
        BuildOffline = $offlineCheck.Checked
        IncludeCamera = $cameraCheck.Checked
    }
    $form.DialogResult = [System.Windows.Forms.DialogResult]::OK
    $form.Close()
})

$result = $form.ShowDialog()
$form.Dispose()
if ($result -eq [System.Windows.Forms.DialogResult]::OK) { $script:ReleaseConfig }
