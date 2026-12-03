<#
.SYNOPSIS
    QLBH Server Manager v2.4 - giao diện thẻ hiện đại (WPF): trạng thái tổng quát, địa chỉ truy cập, công tắc dịch vụ, mã QR điện thoại.
    Khung "Nâng cao" chứa chẩn đoán & tự sửa lỗi, tác vụ nền, nhật ký/bảo trì, cổng web và khởi động cùng Windows.
    Mọi việc nặng chạy ở luồng nền nên cửa sổ không bị đơ. Thu nhỏ/đóng cửa sổ thì thu xuống khay hệ thống.
    Mở bằng QLBH-Manager.bat (tự xin quyền Administrator). Phần xử lý nằm ở qlbh-manager-core.ps1.
#>
[CmdletBinding()]
param([switch] $Background)
$ErrorActionPreference = 'Continue'
Add-Type -AssemblyName PresentationFramework, PresentationCore, WindowsBase, System.Xaml
Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing

# Chỉ cho chạy một bản; bấm .bat lần nữa thì báo thay vì mở thêm cửa sổ.
$script:Mutex = New-Object System.Threading.Mutex($false, 'Global\QLBHManagerGui')
if (-not $script:Mutex.WaitOne(0)) {
    if ($Background) { exit }
    [void][System.Windows.MessageBox]::Show('QLBH Manager đang chạy. Xem biểu tượng QLBH ở khay hệ thống (góc phải thanh taskbar, có thể nằm trong mũi tên ^), bấm đúp để mở cửa sổ.', 'QLBH', 'OK', 'Information')
    exit
}

$script:AppVersion = 'v2.4'
$script:Background = [bool] $Background
$script:Root = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$script:LogQueue = New-Object 'System.Collections.Concurrent.ConcurrentQueue[object]'
$script:Sync = [hashtable]::Synchronized(@{ Run = $true; Refresh = $false; ClearCache = $false; Status = $null; Ips = @(); AppUrlProposal = $null; Steps = @(); StepsStamp = ''; StepsRunning = $false; Todo = @(); Comp = [hashtable]::Synchronized(@{}); Checking = $false; Explicit = $false })
. (Join-Path $PSScriptRoot 'qlbh-manager-core.ps1')
$script:Busy = $false; $script:BusyTitle = ''; $script:Current = $null; $script:Quit = $false; $script:LastStamp = ''; $script:BalloonShown = $false
$script:Ui = $null; $script:Next = $null; $script:Info = $null; $script:LastOverall = ''; $script:LastStepsStamp = ''; $script:ActionErrors = 0
# Nhật ký đầy đủ (xem bằng cửa sổ "Nhật ký" hoặc bấm vào từng thẻ dịch vụ) + ghi ra file để xem lại sau khi mở lại Manager.
$script:History = New-Object 'System.Collections.Generic.List[object]'
$script:HistSeq = 0; $script:OpId = 0; $script:CurOpId = 0; $script:CurOpTitle = ''; $script:LastErrText = ''; $script:SpinI = 0
$script:HistFile = 'C:\ProgramData\QLBH\manager-history.log'
$script:SnapRows = @{}; $script:SvcOn = @{ web = $false; mysql = $false; camera = $false; remote = $false }
$script:CompLabels = [ordered]@{ all = 'Tất cả'; web = 'Web (FrankenPHP)'; https = 'HTTPS LAN'; remote = 'Truy cập từ xa'; mysql = 'MySQL'; camera = 'Camera AI'; tasks = 'Tác vụ nền'; general = 'Hệ thống / chung' }
function Get-LevelOf([string] $Color) { switch ($Color) { 'Firebrick' { return 'Lỗi' } 'DarkOrange' { return 'Cảnh báo' } 'DarkGreen' { return 'OK' } 'SeaGreen' { return 'OK' } 'RoyalBlue' { return 'Đang làm' } default { return 'Thông tin' } } }

# ---------- màu / tiện ích giao diện ----------
$script:BrushCache = @{}
function Get-Brush([string] $Hex) {
    if (-not $script:BrushCache.ContainsKey($Hex)) {
        $b = New-Object System.Windows.Media.SolidColorBrush ([System.Windows.Media.ColorConverter]::ConvertFromString($Hex))
        $b.Freeze(); $script:BrushCache[$Hex] = $b
    }
    return $script:BrushCache[$Hex]
}
# Tên màu do phần lõi dùng (RoyalBlue, SeaGreen ...) -> màu chấm trạng thái / chữ trên nền sáng / chữ trên nền tối (console).
function ConvertTo-DotHex([string] $Name) {
    switch ($Name) { 'SeaGreen' { return '#10B981' } 'DarkGreen' { return '#059669' } 'Firebrick' { return '#EF4444' } 'DarkOrange' { return '#F59E0B' } 'RoyalBlue' { return '#3B82F6' } 'Gray' { return '#94A3B8' } 'DimGray' { return '#64748B' } default { return '#0F172A' } }
}
function ConvertTo-TextHex([string] $Name) {
    switch ($Name) { 'SeaGreen' { return '#059669' } 'DarkGreen' { return '#047857' } 'Firebrick' { return '#DC2626' } 'DarkOrange' { return '#D97706' } 'RoyalBlue' { return '#2563EB' } 'Gray' { return '#64748B' } 'DimGray' { return '#64748B' } default { return '#0F172A' } }
}
function ConvertTo-ConsoleHex([string] $Name) {
    switch ($Name) { 'SeaGreen' { return '#6EE7B7' } 'DarkGreen' { return '#6EE7B7' } 'Firebrick' { return '#FCA5A5' } 'DarkOrange' { return '#FCD34D' } 'RoyalBlue' { return '#93C5FD' } 'Gray' { return '#94A3B8' } 'DimGray' { return '#94A3B8' } default { return '#E2E8F0' } }
}

# ====================================================================================================
# GIAO DIỆN (XAML) - nền sáng, thẻ trắng bo góc, nút xanh/đen, công tắc dịch vụ (theo bản demo).
# ====================================================================================================
$script:ResXaml = @'
<SolidColorBrush x:Key="Muted" Color="#64748B"/>
<SolidColorBrush x:Key="Line" Color="#E6EBF3"/>
<ControlTemplate x:Key="BtnTemplate" TargetType="Button">
  <Grid>
    <Border x:Name="bd" Background="{TemplateBinding Background}" BorderBrush="{TemplateBinding BorderBrush}" BorderThickness="{TemplateBinding BorderThickness}" CornerRadius="10"/>
    <Border x:Name="hv" Background="#0F172A" Opacity="0" CornerRadius="10" IsHitTestVisible="False"/>
    <ContentPresenter Margin="{TemplateBinding Padding}" HorizontalAlignment="Center" VerticalAlignment="Center" RecognizesAccessKey="False"/>
  </Grid>
  <ControlTemplate.Triggers>
    <Trigger Property="IsMouseOver" Value="True"><Setter TargetName="hv" Property="Opacity" Value="0.07"/></Trigger>
    <Trigger Property="IsPressed" Value="True"><Setter TargetName="hv" Property="Opacity" Value="0.14"/></Trigger>
    <Trigger Property="IsEnabled" Value="False"><Setter Property="Opacity" Value="0.45"/></Trigger>
  </ControlTemplate.Triggers>
</ControlTemplate>
<Style x:Key="OutlineBtn" TargetType="Button">
  <Setter Property="Template" Value="{StaticResource BtnTemplate}"/>
  <Setter Property="Background" Value="White"/><Setter Property="BorderBrush" Value="#DCE3EE"/><Setter Property="BorderThickness" Value="1"/>
  <Setter Property="Foreground" Value="#0F172A"/><Setter Property="FontWeight" Value="SemiBold"/><Setter Property="Padding" Value="12,0"/>
  <Setter Property="Height" Value="38"/><Setter Property="Cursor" Value="Hand"/>
</Style>
<Style x:Key="PrimaryBtn" TargetType="Button" BasedOn="{StaticResource OutlineBtn}">
  <Setter Property="Background" Value="#2563EB"/><Setter Property="BorderBrush" Value="#2563EB"/><Setter Property="Foreground" Value="White"/>
</Style>
<Style x:Key="DarkBtn" TargetType="Button" BasedOn="{StaticResource OutlineBtn}">
  <Setter Property="Background" Value="#0F172A"/><Setter Property="BorderBrush" Value="#0F172A"/><Setter Property="Foreground" Value="White"/>
</Style>
<Style x:Key="GhostBtn" TargetType="Button" BasedOn="{StaticResource OutlineBtn}">
  <Setter Property="Background" Value="Transparent"/><Setter Property="BorderThickness" Value="0"/><Setter Property="Foreground" Value="#475569"/>
  <Setter Property="FontWeight" Value="Medium"/><Setter Property="Height" Value="30"/>
</Style>
<Style x:Key="SectionTitle" TargetType="TextBlock">
  <Setter Property="FontSize" Value="11"/><Setter Property="FontWeight" Value="SemiBold"/><Setter Property="Foreground" Value="#94A3B8"/>
</Style>
<Style x:Key="SwitchStyle" TargetType="ToggleButton">
  <Setter Property="Cursor" Value="Hand"/><Setter Property="Width" Value="42"/><Setter Property="Height" Value="24"/>
  <Setter Property="Template">
    <Setter.Value>
      <ControlTemplate TargetType="ToggleButton">
        <Grid Background="Transparent">
          <Border x:Name="track" CornerRadius="12" Background="#CBD5E1"/>
          <Ellipse x:Name="thumb" Width="18" Height="18" Fill="White" HorizontalAlignment="Left" Margin="3,0,0,0"/>
        </Grid>
        <ControlTemplate.Triggers>
          <Trigger Property="IsChecked" Value="True">
            <Setter TargetName="track" Property="Background" Value="#2563EB"/>
            <Setter TargetName="thumb" Property="HorizontalAlignment" Value="Right"/>
            <Setter TargetName="thumb" Property="Margin" Value="0,0,3,0"/>
          </Trigger>
          <Trigger Property="IsEnabled" Value="False"><Setter Property="Opacity" Value="0.45"/></Trigger>
        </ControlTemplate.Triggers>
      </ControlTemplate>
    </Setter.Value>
  </Setter>
</Style>
'@

# Một thẻ dịch vụ: chấm trạng thái + tên + dòng mô tả + công tắc. @@K@@ = khóa, @@T@@ = tên hiển thị, @@C@@ = cột.
$script:CardXaml = @'
<Border x:Name="card_@@K@@" Grid.Column="@@C@@" Margin="@@M@@" Background="White" BorderBrush="#E6EBF3" BorderThickness="1" CornerRadius="12" Padding="12,10" Cursor="Hand">
  <Grid>
    <Grid.ColumnDefinitions><ColumnDefinition Width="*"/><ColumnDefinition Width="Auto"/></Grid.ColumnDefinitions>
    <StackPanel VerticalAlignment="Center" Margin="0,0,8,0">
      <StackPanel Orientation="Horizontal">
        <TextBlock x:Name="dot_@@K@@" Text="●" FontSize="11" Foreground="#94A3B8" VerticalAlignment="Center" Margin="0,0,6,0"/>
        <TextBlock Text="@@T@@" FontWeight="SemiBold" FontSize="12.5" TextTrimming="CharacterEllipsis"/>
      </StackPanel>
      <TextBlock x:Name="sub_@@K@@" Text="Đang kiểm tra ..." FontSize="11" Foreground="#64748B" TextTrimming="CharacterEllipsis" Margin="0,3,0,0"/>
    </StackPanel>
    <ToggleButton x:Name="sw_@@K@@" Grid.Column="1" Style="{StaticResource SwitchStyle}" IsEnabled="False" VerticalAlignment="Center"/>
  </Grid>
</Border>
'@

# Một dòng địa chỉ truy cập: biểu tượng + tên + chip trạng thái + địa chỉ + nút. @@N@@ = tiền tố tên phần tử.
$script:LinkXaml = @'
<Grid Margin="12,9">
  <Grid.ColumnDefinitions><ColumnDefinition Width="*"/><ColumnDefinition Width="Auto"/></Grid.ColumnDefinitions>
  <StackPanel Margin="0,0,10,0" VerticalAlignment="Center">
    <StackPanel Orientation="Horizontal">
      <TextBlock Text="@@T@@" FontWeight="SemiBold" FontSize="12.5"/>
      <Border x:Name="@@N@@Chip" CornerRadius="6" Padding="6,1" Margin="8,0,0,0" Background="#F1F5F9" VerticalAlignment="Center">
        <TextBlock x:Name="@@N@@ChipText" Text="..." FontSize="10.5" FontWeight="SemiBold" Foreground="#64748B"/>
      </Border>
    </StackPanel>
    <TextBlock x:Name="@@N@@Url" Text="Đang kiểm tra ..." FontFamily="Cascadia Mono, Consolas" FontSize="12" Foreground="#64748B" Margin="0,3,0,0" TextTrimming="CharacterEllipsis"/>
  </StackPanel>
  <Button x:Name="@@N@@Btn" Grid.Column="1" Style="{StaticResource OutlineBtn}" Height="32" MinWidth="76" Padding="10,0" FontSize="12" Content="⧉  Chép" VerticalAlignment="Center"/>
</Grid>
'@

$script:ChipXaml = @'
<Border Grid.Column="@@C@@" Margin="@@M@@" Background="#F8FAFC" BorderBrush="#E6EBF3" BorderThickness="1" CornerRadius="10" Padding="12,9">
  <Grid><TextBlock Text="@@T@@" FontSize="12.5" VerticalAlignment="Center"/>
    <Border x:Name="chip@@K@@" HorizontalAlignment="Right" CornerRadius="6" Padding="6,1" Background="#F1F5F9"><TextBlock x:Name="chip@@K@@Text" Text="..." FontSize="10.5" FontWeight="SemiBold" Foreground="#64748B"/></Border></Grid>
</Border>
'@

$cardsRow1 = ($script:CardXaml.Replace('@@K@@', 'web').Replace('@@T@@', 'Web Server').Replace('@@C@@', '0').Replace('@@M@@', '0,0,5,0')) + ($script:CardXaml.Replace('@@K@@', 'mysql').Replace('@@T@@', 'Cơ sở dữ liệu').Replace('@@C@@', '1').Replace('@@M@@', '5,0,0,0'))
$cardsRow2 = ($script:CardXaml.Replace('@@K@@', 'camera').Replace('@@T@@', 'Camera AI').Replace('@@C@@', '0').Replace('@@M@@', '0,0,5,0')) + ($script:CardXaml.Replace('@@K@@', 'remote').Replace('@@T@@', 'Truy cập từ xa').Replace('@@C@@', '1').Replace('@@M@@', '5,0,0,0'))
$linkLan = $script:LinkXaml.Replace('@@N@@', 'lan').Replace('@@T@@', 'Mạng nội bộ (LAN)')
$linkHttps = $script:LinkXaml.Replace('@@N@@', 'https').Replace('@@T@@', 'HTTPS (camera / điện thoại)')
$linkRemote = $script:LinkXaml.Replace('@@N@@', 'remote').Replace('@@T@@', 'Truy cập từ xa')
$chipsA = ($script:ChipXaml.Replace('@@K@@', 'Helper').Replace('@@T@@', 'Helper Service').Replace('@@C@@', '0').Replace('@@M@@', '0,0,5,8')) + ($script:ChipXaml.Replace('@@K@@', 'Cron').Replace('@@T@@', 'Lịch nền (Cron)').Replace('@@C@@', '1').Replace('@@M@@', '5,0,0,8'))
$chipsB = ($script:ChipXaml.Replace('@@K@@', 'Cam').Replace('@@T@@', 'Camera AI Worker').Replace('@@C@@', '0').Replace('@@M@@', '0,0,5,0')) + ($script:ChipXaml.Replace('@@K@@', 'Queue').Replace('@@T@@', 'Queue Worker').Replace('@@C@@', '1').Replace('@@M@@', '5,0,0,0'))

$script:MainXaml = @'
<Window xmlns="http://schemas.microsoft.com/winfx/2006/xaml/presentation"
        xmlns:x="http://schemas.microsoft.com/winfx/2006/xaml"
        Title="QLBH Server Manager" Width="560" Height="740" MinHeight="460"
        WindowStyle="None" AllowsTransparency="True" Background="Transparent" ResizeMode="CanMinimize"
        WindowStartupLocation="CenterScreen" FontFamily="Segoe UI" FontSize="13" Foreground="#0F172A"
        UseLayoutRounding="True" SnapsToDevicePixels="True">
  <Window.Resources>@@RES@@</Window.Resources>
  <Border x:Name="Shell" Margin="12" CornerRadius="16" Background="#F7F9FD" BorderBrush="#DCE3EF" BorderThickness="1">
    <Border.Effect><DropShadowEffect BlurRadius="24" ShadowDepth="4" Opacity="0.28" Color="#0F172A"/></Border.Effect>
    <Grid>

      <!-- ================= MÀN HÌNH CHÍNH ================= -->
      <Grid x:Name="MainView">
        <Grid.RowDefinitions><RowDefinition Height="Auto"/><RowDefinition Height="3"/><RowDefinition Height="*"/><RowDefinition Height="Auto"/></Grid.RowDefinitions>

        <Border x:Name="HeaderBar" Grid.Row="0" Padding="18,14,12,10" Background="Transparent">
          <Grid>
            <Grid.ColumnDefinitions><ColumnDefinition Width="Auto"/><ColumnDefinition Width="*"/><ColumnDefinition Width="Auto"/><ColumnDefinition Width="Auto"/><ColumnDefinition Width="Auto"/></Grid.ColumnDefinitions>
            <Border Width="34" Height="34" CornerRadius="10" Background="#2563EB" VerticalAlignment="Center">
              <TextBlock Text="▤" FontSize="18" Foreground="White" HorizontalAlignment="Center" VerticalAlignment="Center"/>
            </Border>
            <StackPanel Grid.Column="1" Orientation="Horizontal" VerticalAlignment="Center" Margin="12,0,0,0">
              <TextBlock Text="QLBH Server Manager" FontSize="15" FontWeight="SemiBold" VerticalAlignment="Center"/>
              <Border Background="#EEF1F6" CornerRadius="6" Padding="7,2" Margin="10,0,0,0" VerticalAlignment="Center"><TextBlock x:Name="txtVersion" Text="v2.4" FontSize="11" Foreground="#64748B"/></Border>
            </StackPanel>
            <Button x:Name="btnAdvanced" Grid.Column="2" Style="{StaticResource GhostBtn}" Content="⚙  Nâng cao" VerticalAlignment="Center"/>
            <Button x:Name="btnMin" Grid.Column="3" Style="{StaticResource GhostBtn}" Width="34" Padding="0" Content="—" ToolTip="Thu xuống khay hệ thống" VerticalAlignment="Center"/>
            <Button x:Name="btnClose" Grid.Column="4" Style="{StaticResource GhostBtn}" Width="34" Padding="0" Content="✕" ToolTip="Đóng (thu xuống khay, web vẫn chạy)" VerticalAlignment="Center"/>
          </Grid>
        </Border>

        <ProgressBar x:Name="barBusy" Grid.Row="1" IsIndeterminate="True" Foreground="#2563EB" Background="Transparent" BorderThickness="0" Height="3" Visibility="Hidden"/>

        <ScrollViewer Grid.Row="2" VerticalScrollBarVisibility="Auto" HorizontalScrollBarVisibility="Disabled">
          <StackPanel Margin="20,8,20,14">

            <!-- Thẻ trạng thái tổng quát -->
            <Border x:Name="StatusCard" CornerRadius="14" BorderThickness="1" BorderBrush="#BFDBFE" Background="#EFF6FF" Padding="16">
              <StackPanel>
                <Grid>
                  <Grid.ColumnDefinitions><ColumnDefinition Width="Auto"/><ColumnDefinition Width="*"/></Grid.ColumnDefinitions>
                  <Border x:Name="StatusIconBg" Width="44" Height="44" CornerRadius="12" Background="#3B82F6" VerticalAlignment="Top">
                    <TextBlock x:Name="StatusIcon" Text="…" FontSize="22" FontWeight="Bold" Foreground="White" HorizontalAlignment="Center" VerticalAlignment="Center"/>
                  </Border>
                  <StackPanel Grid.Column="1" Margin="12,0,0,0" VerticalAlignment="Center">
                    <TextBlock x:Name="StatusTitle" Text="Đang kiểm tra hệ thống ..." FontSize="16" FontWeight="SemiBold" TextWrapping="Wrap"/>
                    <TextBlock x:Name="StatusSub" Text="Vui lòng chờ trong giây lát." FontSize="12.5" Foreground="#475569" TextWrapping="Wrap" Margin="0,3,0,0"/>
                  </StackPanel>
                </Grid>
                <TextBlock x:Name="StatusDetail" Visibility="Collapsed" FontSize="12" Foreground="#475569" TextWrapping="Wrap" Margin="0,10,0,0"/>
                <Button x:Name="btnNext" Style="{StaticResource DarkBtn}" Content="➜  Làm ngay" Margin="0,12,0,0" Visibility="Collapsed"/>
                <Border Height="1" Background="#1A0F172A" Margin="0,14,0,14"/>
                <Grid>
                  <Grid.ColumnDefinitions><ColumnDefinition Width="1.5*"/><ColumnDefinition Width="10"/><ColumnDefinition Width="1*"/></Grid.ColumnDefinitions>
                  <Button x:Name="btnOpenWeb" Grid.Column="0" Style="{StaticResource PrimaryBtn}" Height="42" Content="↗  Mở trang bán hàng"/>
                  <Button x:Name="btnQr" Grid.Column="2" Style="{StaticResource OutlineBtn}" Height="42" Content="▦  Mã QR điện thoại"/>
                </Grid>
              </StackPanel>
            </Border>

            <!-- Địa chỉ truy cập -->
            <TextBlock Text="ĐỊA CHỈ TRUY CẬP" Style="{StaticResource SectionTitle}" Margin="2,20,0,8"/>
            <Border CornerRadius="12" BorderThickness="1" BorderBrush="#E6EBF3" Background="White">
              <StackPanel>
                @@LAN@@
                <Border Height="1" Background="#F1F5F9"/>
                @@HTTPS@@
                <Border Height="1" Background="#F1F5F9"/>
                @@REMOTE@@
              </StackPanel>
            </Border>

            <!-- Dịch vụ hệ thống -->
            <Grid Margin="2,20,0,8">
              <TextBlock Text="DỊCH VỤ HỆ THỐNG" Style="{StaticResource SectionTitle}"/>
              <TextBlock x:Name="svcCount" Text="" FontSize="11" FontWeight="SemiBold" Foreground="#64748B" HorizontalAlignment="Right"/>
            </Grid>
            <Grid Margin="0,0,0,10"><Grid.ColumnDefinitions><ColumnDefinition Width="*"/><ColumnDefinition Width="*"/></Grid.ColumnDefinitions>@@CARDS1@@</Grid>
            <Grid><Grid.ColumnDefinitions><ColumnDefinition Width="*"/><ColumnDefinition Width="*"/></Grid.ColumnDefinitions>@@CARDS2@@</Grid>
          </StackPanel>
        </ScrollViewer>

        <Border Grid.Row="3" Background="#F1F5F9" CornerRadius="0,0,15,15" Padding="20,10">
          <Grid>
            <Grid.ColumnDefinitions><ColumnDefinition Width="*"/><ColumnDefinition Width="Auto"/></Grid.ColumnDefinitions>
            <StackPanel Orientation="Horizontal" VerticalAlignment="Center">
              <TextBlock x:Name="footDot" Text="●" Foreground="#94A3B8" FontSize="10" VerticalAlignment="Center" Margin="0,0,6,0"/>
              <TextBlock x:Name="txtFooter" Text="Đang kiểm tra ..." FontSize="11.5" Foreground="#64748B" VerticalAlignment="Center" TextTrimming="CharacterEllipsis" MaxWidth="260"/>
            </StackPanel>
            <Button x:Name="btnTools" Grid.Column="1" Style="{StaticResource OutlineBtn}" Height="32" FontSize="12" Content="⚒  Công cụ &amp; Sửa lỗi  ▴"/>
          </Grid>
        </Border>
      </Grid>

      <!-- ================= KHUNG NÂNG CAO ================= -->
      <Border x:Name="AdvView" Visibility="Collapsed" CornerRadius="16" Background="#F7F9FD">
        <Grid>
          <Grid.RowDefinitions><RowDefinition Height="Auto"/><RowDefinition Height="*"/></Grid.RowDefinitions>
          <Border Padding="14,12" Background="#F1F5F9" CornerRadius="16,16,0,0">
            <Grid>
              <Grid.ColumnDefinitions><ColumnDefinition Width="Auto"/><ColumnDefinition Width="*"/><ColumnDefinition Width="Auto"/></Grid.ColumnDefinitions>
              <Button x:Name="btnAdvBack" Style="{StaticResource GhostBtn}" Width="36" Padding="0" Content="←" FontSize="16"/>
              <TextBlock Grid.Column="1" Text="Cài đặt &amp; Xử lý sự cố nâng cao" FontWeight="Bold" FontSize="14" VerticalAlignment="Center" Margin="6,0,0,0"/>
              <Button x:Name="btnAdvClose" Grid.Column="2" Style="{StaticResource GhostBtn}" Content="Đóng"/>
            </Grid>
          </Border>
          <ScrollViewer Grid.Row="1" VerticalScrollBarVisibility="Auto" HorizontalScrollBarVisibility="Disabled">
            <StackPanel Margin="18,14,18,16">
              <Border CornerRadius="12" BorderThickness="1" BorderBrush="#BFDBFE" Background="#EFF6FF" Padding="14">
                <Grid>
                  <Grid.ColumnDefinitions><ColumnDefinition Width="*"/><ColumnDefinition Width="Auto"/></Grid.ColumnDefinitions>
                  <StackPanel VerticalAlignment="Center" Margin="0,0,12,0">
                    <TextBlock Text="Chẩn đoán &amp; Tự sửa lỗi" FontSize="14" FontWeight="SemiBold"/>
                    <TextBlock Text="Tự động kiểm tra cổng mạng, SSL, PHP, MySQL, giao diện và tự sửa phần thiếu." FontSize="12" Foreground="#475569" TextWrapping="Wrap" Margin="0,3,0,0"/>
                  </StackPanel>
                  <Button x:Name="btnDoctor" Grid.Column="1" Style="{StaticResource PrimaryBtn}" Height="38" Content="✚  Kiểm tra ngay" VerticalAlignment="Center"/>
                </Grid>
              </Border>
              <Border x:Name="StepsCard" Visibility="Collapsed" Margin="0,10,0,0" CornerRadius="12" BorderThickness="1" BorderBrush="#E6EBF3" Background="White" Padding="14,12">
                <TextBlock x:Name="txtSteps" TextWrapping="Wrap" FontSize="12.5" LineHeight="19"/>
              </Border>

              <TextBlock Text="TÁC VỤ NỀN (BACKGROUND WORKERS)" Style="{StaticResource SectionTitle}" Margin="2,18,0,8"/>
              <Border CornerRadius="12" BorderThickness="1" BorderBrush="#E6EBF3" Background="White" Padding="10,10,10,10">
                <StackPanel>
                  <Grid><Grid.ColumnDefinitions><ColumnDefinition Width="*"/><ColumnDefinition Width="*"/></Grid.ColumnDefinitions>@@CHIPS_A@@</Grid>
                  <Grid><Grid.ColumnDefinitions><ColumnDefinition Width="*"/><ColumnDefinition Width="*"/></Grid.ColumnDefinitions>@@CHIPS_B@@</Grid>
                </StackPanel>
              </Border>

              <TextBlock Text="NHẬT KÝ &amp; BẢO TRÌ" Style="{StaticResource SectionTitle}" Margin="2,18,0,8"/>
              <UniformGrid Columns="3">
                <Button x:Name="btnAdvLog" Style="{StaticResource OutlineBtn}" Margin="0,0,5,0" FontSize="12" Content="☰  Nhật ký hệ thống"/>
                <Button x:Name="btnAdvLaravel" Style="{StaticResource OutlineBtn}" Margin="5,0,5,0" FontSize="12" Content="Mở laravel.log"/>
                <Button x:Name="btnAdvMaint" Style="{StaticResource OutlineBtn}" Margin="5,0,0,0" FontSize="12" Content="Bảo trì  ▾"/>
              </UniformGrid>
              <Border Margin="0,10,0,0" CornerRadius="10" Background="#0F172A" Padding="10,8">
                <ScrollViewer x:Name="svConsole" Height="150" VerticalScrollBarVisibility="Auto" HorizontalScrollBarVisibility="Disabled">
                  <TextBlock x:Name="txtConsole" FontFamily="Cascadia Mono, Consolas" FontSize="11" Foreground="#E2E8F0" TextWrapping="Wrap"/>
                </ScrollViewer>
              </Border>

              <TextBlock Text="CẤU HÌNH WEB &amp; KHỞI ĐỘNG" Style="{StaticResource SectionTitle}" Margin="2,18,0,8"/>
              <Border CornerRadius="12" BorderThickness="1" BorderBrush="#E6EBF3" Background="White" Padding="14">
                <StackPanel>
                  <StackPanel Orientation="Horizontal">
                    <TextBlock Text="Cổng HTTP:" VerticalAlignment="Center" FontWeight="Medium" Margin="0,0,8,0"/>
                    <TextBox x:Name="txtPort" Width="70" Text="8080" FontFamily="Consolas" Padding="6,4" VerticalContentAlignment="Center"/>
                  </StackPanel>
                  <CheckBox x:Name="chkProd" Margin="0,10,0,0" Content="Chạy thật (production, tự chạy cùng Windows, thường cổng 80)"/>
                  <TextBlock Text="TỰ KHỞI CHẠY (chỉ chạy khi được tích)" Style="{StaticResource SectionTitle}" Margin="0,16,0,6"/>
                  <CheckBox x:Name="chkAutoWin" Margin="0,4,0,0" Content="Mở QLBH Manager khi đăng nhập Windows (chạy ẩn dưới khay)"/>
                  <CheckBox x:Name="chkAutoSvc" Margin="0,6,0,0" Content="Khi Manager mở, tự bật web / MySQL / Camera AI nếu đang tắt"/>
                  <CheckBox x:Name="chkAutoWeb" Margin="0,6,0,0" Content="Tự mở trang bán hàng trên máy này"/>
                  <CheckBox x:Name="chkAutoQr" Margin="0,6,0,0" Content="Tự hiện mã QR điện thoại (ưu tiên HTTPS)"/>
                  <Button x:Name="btnApply" Style="{StaticResource DarkBtn}" Margin="0,12,0,0" Content="↻  Áp dụng cổng &amp; cập nhật FrankenPHP"/>
                </StackPanel>
              </Border>
            </StackPanel>
          </ScrollViewer>
        </Grid>
      </Border>

      <!-- ================= MÃ QR ================= -->
      <Border x:Name="QrView" Visibility="Collapsed" CornerRadius="16" Background="#B30F172A">
        <Border Width="340" CornerRadius="16" Background="White" BorderBrush="#E6EBF3" BorderThickness="1" VerticalAlignment="Center" HorizontalAlignment="Center" Padding="20">
          <StackPanel>
            <Grid>
              <TextBlock Text="Kết nối nhanh trên điện thoại" FontSize="14" FontWeight="Bold" VerticalAlignment="Center"/>
              <Button x:Name="btnQrClose" Style="{StaticResource GhostBtn}" Width="30" Height="28" Padding="0" Content="✕" HorizontalAlignment="Right"/>
            </Grid>
            <ComboBox x:Name="cmbQr" Margin="0,12,0,0" Padding="8,5"/>
            <Border Margin="0,12,0,0" Background="#F8FAFC" BorderBrush="#E6EBF3" BorderThickness="1" CornerRadius="12" Padding="14">
              <StackPanel>
                <ContentControl x:Name="qrHost" HorizontalAlignment="Center" Height="220" Width="220"/>
                <TextBlock x:Name="txtQrUrl" FontFamily="Cascadia Mono, Consolas" FontSize="11.5" Foreground="#2563EB" FontWeight="SemiBold" TextAlignment="Center" TextWrapping="Wrap" Margin="0,10,0,0"/>
              </StackPanel>
            </Border>
            <TextBlock x:Name="txtQrHint" Text="Mở Camera trên điện thoại (cùng Wi-Fi cửa hàng) và quét mã để vào trang bán hàng." FontSize="11.5" Foreground="#64748B" TextWrapping="Wrap" Margin="0,10,0,0"/>
            <Button x:Name="btnQrCopy" Style="{StaticResource PrimaryBtn}" Margin="0,12,0,0" Content="⧉  Sao chép đường dẫn"/>
          </StackPanel>
        </Border>
      </Border>

    </Grid>
  </Border>
</Window>
'@
$script:MainXaml = $script:MainXaml.Replace('@@LAN@@', $linkLan).Replace('@@HTTPS@@', $linkHttps).Replace('@@REMOTE@@', $linkRemote).Replace('@@CARDS1@@', $cardsRow1).Replace('@@CARDS2@@', $cardsRow2).Replace('@@CHIPS_A@@', $chipsA).Replace('@@CHIPS_B@@', $chipsB)

$script:LogXaml = @'
<Window xmlns="http://schemas.microsoft.com/winfx/2006/xaml/presentation"
        xmlns:x="http://schemas.microsoft.com/winfx/2006/xaml"
        Title="QLBH - Nhật ký" Width="1000" Height="660" MinWidth="640" MinHeight="420"
        WindowStartupLocation="CenterScreen" Background="#F7F9FD" FontFamily="Segoe UI" FontSize="13" Foreground="#0F172A">
  <Window.Resources>@@RES@@</Window.Resources>
  <Grid Margin="14">
    <Grid.RowDefinitions><RowDefinition Height="Auto"/><RowDefinition Height="*"/><RowDefinition Height="8"/><RowDefinition Height="190"/></Grid.RowDefinitions>
    <WrapPanel Grid.Row="0" Margin="0,0,0,10">
      <TextBlock Text="Thành phần:" VerticalAlignment="Center" Margin="0,0,6,0"/>
      <ComboBox x:Name="cmbComp" Width="170" Margin="0,0,12,0"/>
      <CheckBox x:Name="chkBad" Content="Chỉ lỗi / cảnh báo" VerticalAlignment="Center" Margin="0,0,12,0"/>
      <Button x:Name="btnLogCopy" Style="{StaticResource OutlineBtn}" Height="30" FontSize="12" Content="Chép nhật ký đang xem" Margin="0,0,6,0"/>
      <Button x:Name="btnLogFile" Style="{StaticResource OutlineBtn}" Height="30" FontSize="12" Content="Mở file nhật ký" Margin="0,0,6,0"/>
      <Button x:Name="btnLogClear" Style="{StaticResource OutlineBtn}" Height="30" FontSize="12" Content="Xóa màn hình" Margin="0,0,10,0"/>
      <TextBlock x:Name="lblLogCount" VerticalAlignment="Center" Foreground="#64748B"/>
    </WrapPanel>
    <ListView x:Name="lvLog" Grid.Row="1" BorderBrush="#E6EBF3" FontSize="12">
      <ListView.ItemContainerStyle>
        <Style TargetType="ListViewItem">
          <Setter Property="Foreground" Value="#334155"/>
          <Style.Triggers>
            <DataTrigger Binding="{Binding Level}" Value="Lỗi"><Setter Property="Foreground" Value="#DC2626"/><Setter Property="Background" Value="#FEF2F2"/></DataTrigger>
            <DataTrigger Binding="{Binding Level}" Value="Cảnh báo"><Setter Property="Foreground" Value="#B45309"/></DataTrigger>
            <DataTrigger Binding="{Binding Level}" Value="OK"><Setter Property="Foreground" Value="#047857"/></DataTrigger>
          </Style.Triggers>
        </Style>
      </ListView.ItemContainerStyle>
      <ListView.View>
        <GridView>
          <GridViewColumn Header="Giờ" Width="70" DisplayMemberBinding="{Binding TimeText}"/>
          <GridViewColumn Header="Thành phần" Width="125" DisplayMemberBinding="{Binding CompLabel}"/>
          <GridViewColumn Header="Mức" Width="70" DisplayMemberBinding="{Binding Level}"/>
          <GridViewColumn Header="Tác vụ" Width="170" DisplayMemberBinding="{Binding OpTitle}"/>
          <GridViewColumn Header="Nội dung" Width="520" DisplayMemberBinding="{Binding First}"/>
        </GridView>
      </ListView.View>
    </ListView>
    <TextBox x:Name="txtDetail" Grid.Row="3" IsReadOnly="True" FontFamily="Consolas" FontSize="12" TextWrapping="Wrap" VerticalScrollBarVisibility="Auto" Padding="8" BorderBrush="#E6EBF3"/>
  </Grid>
</Window>
'@

# ====================================================================================================
# MÃ QR (byte mode, mức sửa lỗi L, phiên bản 1-5 = tối đa 106 byte, mặt nạ 0) - tự tạo, không cần thư viện ngoài.
# ====================================================================================================
$script:QrData = @(0, 19, 34, 55, 80, 108); $script:QrEcN = @(0, 7, 10, 15, 20, 26); $script:QrAlign = @(0, 0, 18, 22, 26, 30)
$script:GfExp = New-Object 'int[]' 512; $script:GfLog = New-Object 'int[]' 256
$gx = 1
for ($gi = 0; $gi -lt 255; $gi++) { $script:GfExp[$gi] = $gx; $script:GfLog[$gx] = $gi; $gx = $gx -shl 1; if ($gx -band 256) { $gx = $gx -bxor 0x11D } }
for ($gi = 255; $gi -lt 512; $gi++) { $script:GfExp[$gi] = $script:GfExp[$gi - 255] }
function Qr-Mul([int] $A, [int] $B) { if ($A -eq 0 -or $B -eq 0) { return 0 }; return $script:GfExp[$script:GfLog[$A] + $script:GfLog[$B]] }
function Qr-Ec([int[]] $Data, [int] $N) {
    $g = New-Object 'int[]' 1; $g[0] = 1
    for ($i = 0; $i -lt $N; $i++) {
        $ng = New-Object 'int[]' ($g.Length + 1)
        for ($j = 0; $j -lt $g.Length; $j++) {
            $ng[$j] = $ng[$j] -bxor $g[$j]
            $ng[$j + 1] = $ng[$j + 1] -bxor (Qr-Mul $g[$j] $script:GfExp[$i])
        }
        $g = $ng
    }
    $r = New-Object 'int[]' $N
    foreach ($d in $Data) {
        $f = $d -bxor $r[0]
        for ($j = 0; $j -lt ($N - 1); $j++) { $r[$j] = $r[$j + 1] }
        $r[$N - 1] = 0
        for ($j = 0; $j -lt $N; $j++) { $r[$j] = $r[$j] -bxor (Qr-Mul $g[$j + 1] $f) }
    }
    return , $r
}
function Qr-SetF([int] $X, [int] $Y, [bool] $Dark) {
    $n = $script:QrN
    if ($X -ge 0 -and $X -lt $n -and $Y -ge 0 -and $Y -lt $n) {
        if ($Dark) { $script:QrM[$Y, $X] = 1 } else { $script:QrM[$Y, $X] = 0 }
        $script:QrF[$Y, $X] = 1
    }
}
# Trả về ma trận [hàng, cột] (1 = ô tối) hoặc $null nếu nội dung quá dài (> 106 byte).
function New-QrMatrix([string] $Text) {
    $bytes = [System.Text.Encoding]::UTF8.GetBytes($Text)
    $v = 0
    for ($i = 1; $i -le 5; $i++) { if ($bytes.Length -le ($script:QrData[$i] - 2)) { $v = $i; break } }
    if ($v -eq 0) { return $null }
    $bits = New-Object 'System.Collections.Generic.List[int]'
    $put = { param($val, $count) for ($k = $count - 1; $k -ge 0; $k--) { [void] $bits.Add(($val -shr $k) -band 1) } }
    & $put 4 4
    & $put $bytes.Length 8
    foreach ($b in $bytes) { & $put ([int] $b) 8 }
    $cap = $script:QrData[$v] * 8
    & $put 0 ([Math]::Min(4, $cap - $bits.Count))
    while (($bits.Count % 8) -ne 0) { [void] $bits.Add(0) }
    $cwList = New-Object 'System.Collections.Generic.List[int]'
    for ($i = 0; $i -lt $bits.Count; $i += 8) {
        $val = 0
        for ($k = 0; $k -lt 8; $k++) { $val = ($val -shl 1) -bor $bits[$i + $k] }
        [void] $cwList.Add($val)
    }
    $padIdx = 0
    while ($cwList.Count -lt $script:QrData[$v]) { if (($padIdx % 2) -eq 0) { [void] $cwList.Add(0xEC) } else { [void] $cwList.Add(0x11) }; $padIdx++ }
    $ecw = Qr-Ec ([int[]] $cwList.ToArray()) $script:QrEcN[$v]
    foreach ($e in $ecw) { [void] $cwList.Add([int] $e) }
    $n = 17 + 4 * $v
    $script:QrN = $n
    $script:QrM = New-Object 'int[,]' $n, $n
    $script:QrF = New-Object 'int[,]' $n, $n
    # 3 góc định vị + dải phân cách
    foreach ($c in @(@(0, 0), @(($n - 7), 0), @(0, ($n - 7)))) {
        for ($dy = -1; $dy -le 7; $dy++) {
            for ($dx = -1; $dx -le 7; $dx++) {
                $dark = ($dx -ge 0 -and $dx -le 6 -and $dy -ge 0 -and $dy -le 6 -and ($dx -eq 0 -or $dx -eq 6 -or $dy -eq 0 -or $dy -eq 6 -or ($dx -ge 2 -and $dx -le 4 -and $dy -ge 2 -and $dy -le 4)))
                Qr-SetF ($c[0] + $dx) ($c[1] + $dy) $dark
            }
        }
    }
    # đường timing
    for ($i = 8; $i -lt ($n - 8); $i++) { Qr-SetF $i 6 (($i % 2) -eq 0); Qr-SetF 6 $i (($i % 2) -eq 0) }
    # ô căn chỉnh (từ phiên bản 2)
    if ($v -ge 2) {
        $ac = $script:QrAlign[$v]
        for ($dy = -2; $dy -le 2; $dy++) { for ($dx = -2; $dx -le 2; $dx++) { Qr-SetF ($ac + $dx) ($ac + $dy) ([Math]::Max([Math]::Abs($dx), [Math]::Abs($dy)) -ne 1) } }
    }
    # giữ chỗ vùng thông tin định dạng + ô tối cố định
    for ($i = 0; $i -lt 9; $i++) { $script:QrF[$i, 8] = 1; $script:QrF[8, $i] = 1 }
    for ($i = 0; $i -lt 8; $i++) { $script:QrF[8, ($n - 1 - $i)] = 1; $script:QrF[($n - 1 - $i), 8] = 1 }
    Qr-SetF 8 ($n - 8) $true
    # dữ liệu theo đường zigzag
    $all = New-Object 'System.Collections.Generic.List[int]'
    foreach ($cw in $cwList) { for ($k = 7; $k -ge 0; $k--) { [void] $all.Add(($cw -shr $k) -band 1) } }
    if ($v -ge 2) { for ($k = 0; $k -lt 7; $k++) { [void] $all.Add(0) } }
    $idx = 0; $right = $n - 1
    while ($right -ge 1) {
        if ($right -eq 6) { $right = 5 }
        $upward = ((($right + 1) -band 2) -eq 0)
        for ($vert = 0; $vert -lt $n; $vert++) {
            for ($j = 0; $j -lt 2; $j++) {
                $x = $right - $j
                if ($upward) { $y = $n - 1 - $vert } else { $y = $vert }
                if ($script:QrF[$y, $x] -eq 0 -and $idx -lt $all.Count) { $script:QrM[$y, $x] = $all[$idx]; $idx++ }
            }
        }
        $right -= 2
    }
    # mặt nạ 0: đảo ô (x + y) chẵn
    for ($y = 0; $y -lt $n; $y++) { for ($x = 0; $x -lt $n; $x++) { if ($script:QrF[$y, $x] -eq 0 -and ((($x + $y) % 2) -eq 0)) { $script:QrM[$y, $x] = $script:QrM[$y, $x] -bxor 1 } } }
    # thông tin định dạng: mức L (01) + mặt nạ 0
    $d = 8; $r = $d -shl 10
    for ($i = 14; $i -ge 10; $i--) { if ((($r -shr $i) -band 1) -eq 1) { $r = $r -bxor (0x537 -shl ($i - 10)) } }
    $fb = (($d -shl 10) -bor $r) -bxor 0x5412
    for ($i = 0; $i -lt 6; $i++) { $script:QrM[$i, 8] = ($fb -shr $i) -band 1 }
    $script:QrM[7, 8] = ($fb -shr 6) -band 1; $script:QrM[8, 8] = ($fb -shr 7) -band 1; $script:QrM[8, 7] = ($fb -shr 8) -band 1
    for ($i = 9; $i -lt 15; $i++) { $script:QrM[8, (14 - $i)] = ($fb -shr $i) -band 1 }
    for ($i = 0; $i -lt 8; $i++) { $script:QrM[8, ($n - 1 - $i)] = ($fb -shr $i) -band 1 }
    for ($i = 8; $i -lt 15; $i++) { $script:QrM[($n - 15 + $i), 8] = ($fb -shr $i) -band 1 }
    $script:QrM[($n - 8), 8] = 1
    return , $script:QrM
}
# Vẽ ma trận thành một hình WPF (1 đường vẽ duy nhất, co giãn theo khung).
function New-QrVisual([string] $Text) {
    $m = New-QrMatrix $Text
    if ($null -eq $m) { return $null }
    $n = $script:QrN
    $sb = New-Object System.Text.StringBuilder
    for ($y = 0; $y -lt $n; $y++) { for ($x = 0; $x -lt $n; $x++) { if ($script:QrM[$y, $x] -eq 1) { [void] $sb.Append(('M{0},{1}h1v1h-1z' -f ($x + 4), ($y + 4))) } } }
    $path = New-Object System.Windows.Shapes.Path
    $path.Data = [System.Windows.Media.Geometry]::Parse($sb.ToString())
    $path.Fill = Get-Brush '#0F172A'
    [System.Windows.Media.RenderOptions]::SetEdgeMode($path, [System.Windows.Media.EdgeMode]::Aliased)
    $grid = New-Object System.Windows.Controls.Grid
    $grid.Width = $n + 8; $grid.Height = $n + 8; $grid.Background = [System.Windows.Media.Brushes]::White
    [void] $grid.Children.Add($path)
    $vb = New-Object System.Windows.Controls.Viewbox
    $vb.Width = 220; $vb.Height = 220; $vb.Stretch = 'Uniform'; $vb.Child = $grid
    return $vb
}

# ====================================================================================================
# LUỒNG NỀN + TÁC VỤ (mọi việc nặng chạy ở runspace riêng, giao diện chỉ đọc kết quả)
# ====================================================================================================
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

# ---------- dựng cửa sổ từ XAML ----------
function New-XamlWindow([string] $Xaml) {
    $x = $Xaml.Replace('@@RES@@', $script:ResXaml)
    return [System.Windows.Markup.XamlReader]::Parse($x)
}
$script:App = New-Object System.Windows.Application
$script:App.ShutdownMode = 'OnExplicitShutdown'
$script:win = New-XamlWindow $script:MainXaml
$script:El = @{}
foreach ($nm in ('Shell MainView HeaderBar txtVersion btnAdvanced btnMin btnClose barBusy StatusCard StatusIconBg StatusIcon StatusTitle StatusSub StatusDetail btnNext btnOpenWeb btnQr lanChip lanChipText lanUrl lanBtn httpsChip httpsChipText httpsUrl httpsBtn remoteChip remoteChipText remoteUrl remoteBtn svcCount card_web dot_web sub_web sw_web card_mysql dot_mysql sub_mysql sw_mysql card_camera dot_camera sub_camera sw_camera card_remote dot_remote sub_remote sw_remote footDot txtFooter btnTools AdvView btnAdvBack btnAdvClose btnDoctor StepsCard txtSteps chipHelper chipHelperText chipCron chipCronText chipCam chipCamText chipQueue chipQueueText btnAdvLog btnAdvLaravel btnAdvMaint svConsole txtConsole txtPort chkProd btnApply QrView btnQrClose cmbQr qrHost txtQrUrl txtQrHint btnQrCopy chkAutoWin chkAutoSvc chkAutoWeb chkAutoQr' -split ' ')) { if ($nm) { $script:El[$nm] = $script:win.FindName($nm) } }
$El = $script:El
$win = $script:win
if ($script:Background) {
    # Chạy ngầm cùng Windows: dựng cửa sổ ngoài màn hình, không lên taskbar, rồi ẩn ngay khi nạp xong (không nháy giao diện).
    $win.WindowStartupLocation = 'Manual'; $win.Left = -32000; $win.Top = -32000
    $win.ShowInTaskbar = $false; $win.ShowActivated = $false
    $script:BalloonShown = $true
}
$wa = [System.Windows.SystemParameters]::WorkArea
$win.Height = [Math]::Min(740, $wa.Height - 10)
$El.txtVersion.Text = $script:AppVersion

function Confirm-Box([string] $Text, [string] $Icon = 'Question') { return ([System.Windows.MessageBox]::Show($Text, 'QLBH', 'YesNo', $Icon) -eq 'Yes') }
function Set-Clip([string] $Text) { try { [System.Windows.Clipboard]::SetText($Text); return $true } catch { return $false } }

# ---------- biểu tượng khay ----------
function New-DotIcon([string] $ColorName) {
    $bmp = New-Object System.Drawing.Bitmap 16, 16
    $g = [System.Drawing.Graphics]::FromImage($bmp); $g.SmoothingMode = 'AntiAlias'; $g.Clear([System.Drawing.Color]::Transparent)
    $brush = New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromName($ColorName))
    $g.FillEllipse($brush, 1, 1, 14, 14); $brush.Dispose(); $g.Dispose()
    $h = $bmp.GetHicon(); return [System.Drawing.Icon]::FromHandle($h)
}

# ---------- trạng thái bận ----------
function Set-Busy([bool] $Value, [string] $Title = '') {
    $script:Busy = $Value; $script:BusyTitle = $Title
    if ($Value) { $El.barBusy.Visibility = 'Visible' } else { $El.barBusy.Visibility = 'Hidden' }
    Update-StateButtons
    Update-Hero
}
function Start-Action([string] $Title, [string] $Code, [string] $Comp = '', [string] $Working = '') {
    if ($script:Busy) { Log 'Đang xử lý việc trước, vui lòng chờ ...' 'DarkOrange'; return }
    $script:ActionErrors = 0; $script:LastErrText = ''
    $script:OpId++; $script:CurOpId = $script:OpId; $script:CurOpTitle = $Title
    if ($Comp) { Set-Comp $Comp 'working' $(if ($Working) { $Working } else { "Đang $Title ..." }) }
    Log "▶ $Title ..." 'Black' $(if ($Comp) { $Comp } else { 'general' })
    $w = New-Worker $Code
    $script:Current = [pscustomobject]@{ PS = $w.PS; RS = $w.RS; Handle = $w.Handle; Title = $Title; Code = $Code; Comp = $Comp }
    Set-Busy $true $Title
}

# ---------- nhật ký: lịch sử + console nhỏ ở khung Nâng cao ----------
function Add-ConsoleLine([string] $Text, [string] $Color) {
    $tb = $El.txtConsole
    $r = New-Object System.Windows.Documents.Run ($Text)
    $r.Foreground = Get-Brush (ConvertTo-ConsoleHex $Color)
    [void] $tb.Inlines.Add($r); [void] $tb.Inlines.Add((New-Object System.Windows.Documents.LineBreak))
    while ($tb.Inlines.Count -gt 800) { $tb.Inlines.Remove($tb.Inlines.FirstInline); $tb.Inlines.Remove($tb.Inlines.FirstInline) }
}
function Drain-Log {
    $item = $null; $n = 0; $sb = $null
    while ($n -lt 500 -and $script:LogQueue.TryDequeue([ref] $item)) {
        $n++
        if ($item.Color -eq 'Firebrick') { $script:ActionErrors++; $script:LastErrText = [string] $item.Text }
        $script:HistSeq++
        $comp = [string] $item.Comp; if (-not $comp) { $comp = 'general' }
        $label = $script:CompLabels[$comp]; if (-not $label) { $label = $comp }
        $first = (([string] $item.Text) -split "`r?`n")[0].Trim()
        $entry = [pscustomobject]@{ Seq = $script:HistSeq; Time = $item.Time; TimeText = $item.Time.ToString('HH:mm:ss'); Comp = $comp; CompLabel = $label; Level = (Get-LevelOf $item.Color); Color = $item.Color; Text = [string] $item.Text; First = $first; OpId = $script:CurOpId; OpTitle = $script:CurOpTitle }
        $script:History.Add($entry)
        if ($null -eq $sb) { $sb = New-Object System.Text.StringBuilder }
        [void] $sb.AppendLine(('{0:yyyy-MM-dd HH:mm:ss} [{1}] [{2}] {3}' -f $entry.Time, $comp, $entry.Level, ($entry.Text -replace '\r?\n', ' | ')))
        Add-ConsoleLine ('{0}  {1}' -f $entry.TimeText, $item.Text) ([string] $item.Color)
    }
    if ($n -gt 0) { $El.svConsole.ScrollToEnd() }
    if ($script:History.Count -gt 6000) { $script:History.RemoveRange(0, 1000) }
    if ($sb) {
        try {
            New-Item -ItemType Directory -Force -Path (Split-Path $script:HistFile -Parent) | Out-Null
            if ((Test-Path -LiteralPath $script:HistFile) -and (Get-Item -LiteralPath $script:HistFile).Length -gt 2MB) { Move-Item -LiteralPath $script:HistFile -Destination ($script:HistFile + '.1') -Force }
            [IO.File]::AppendAllText($script:HistFile, $sb.ToString(), [Text.UTF8Encoding]::new($false))
        } catch { }
    }
    if ($n -gt 0) { Refresh-LogWindow }
}
function Complete-Action {
    $c = $script:Current; $script:Current = $null
    try { [void] $c.PS.EndInvoke($c.Handle) } catch { Log ("Lỗi: " + $_.Exception.Message) 'Firebrick' }
    foreach ($e in $c.PS.Streams.Error) { Log ("Lỗi: " + $e.ToString()) 'Firebrick' }
    $c.PS.Dispose(); $c.RS.Dispose()
    Drain-Log
    if ([string] $c.Code -match 'Invoke-Doctor|Show-LastError') { Log "■ $($c.Title) kết thúc (xem kết quả ở khung tiến trình và nhật ký)." 'Black' }
    elseif ($script:ActionErrors -gt 0) { Log "■ $($c.Title): KẾT THÚC NHƯNG CÓ LỖI - chưa hoàn thành. Đọc các dòng đỏ ở trên để biết nguyên nhân." 'Firebrick' }
    else { Log "■ $($c.Title) xong." 'DarkGreen' }
    Drain-Log; $script:CurOpId = 0; $script:CurOpTitle = ''
    foreach ($k in @($script:Sync.Comp.Keys)) {
        $ov = $script:Sync.Comp[$k]
        if ($ov -and -not $ov.Sticky) {
            if ($script:ActionErrors -gt 0 -and $k -eq $c.Comp) {
                $why = ([string] $script:LastErrText) -replace '\s+', ' '; if ($why.Length -gt 150) { $why = $why.Substring(0, 150) + ' ...' }
                Set-Comp $k 'error' ('Lỗi: ' + $why + ' (bấm để xem nhật ký)') $true
            } else { $script:Sync.Comp.Remove($k) }
        }
    }
    Set-Busy $false
    $p = $script:Sync.AppUrlProposal
    if ($p) {
        $script:Sync.AppUrlProposal = $null
        if (Confirm-Box "Đổi APP_URL từ:`n$($p.Old)`nsang:`n$($p.New) ?") { Start-Action 'Đổi APP_URL' ("Set-EnvValue 'APP_URL' '" + $p.New + "'; Invoke-ArtisanAction 'config:clear'; Request-Refresh") }
    }
}

# ---------- khung tiến trình kiểm tra (trong Nâng cao) ----------
function Add-Run($Tb, [string] $Text, [string] $Color, [bool] $Bold = $false) {
    $r = New-Object System.Windows.Documents.Run ($Text)
    $r.Foreground = Get-Brush (ConvertTo-TextHex $Color)
    if ($Bold) { $r.FontWeight = [System.Windows.FontWeights]::SemiBold }
    [void] $Tb.Inlines.Add($r)
}
function Update-StepsPanel {
    $stamp = [string] $script:Sync.StepsStamp
    if (-not $stamp -or $stamp -eq $script:LastStepsStamp) { return }
    $script:LastStepsStamp = $stamp
    $steps = @($script:Sync.Steps | Where-Object { $_ })
    $tb = $El.txtSteps
    if ($steps.Count -eq 0) { $El.StepsCard.Visibility = 'Collapsed'; return }
    $El.StepsCard.Visibility = 'Visible'
    $tb.Inlines.Clear()
    foreach ($st in $steps) {
        $icon = '✗'; $col = 'Firebrick'
        switch ([string] $st.State) { 'running' { $icon = '▶'; $col = 'RoyalBlue' } 'ok' { $icon = '✓'; $col = 'SeaGreen' } 'warn' { $icon = '!'; $col = 'DarkOrange' } }
        Add-Run $tb ("{0}  [{1}/{2}] {3}" -f $icon, $st.N, $st.Total, $st.Title) $col $true
        if ($st.State -eq 'running') {
            Add-Run $tb ("`n        Kiểm tra: " + $st.Check) 'DimGray'
            Add-Run $tb ("`n        " + $st.Detail) 'RoyalBlue'
        } else { Add-Run $tb (' - ' + $st.Detail) $col }
        Add-Run $tb "`n" 'Black'
    }
    if (-not $script:Sync.StepsRunning) {
        $todo = @($script:Sync.Todo | Where-Object { $_ })
        if ($todo.Count -gt 0) {
            Add-Run $tb "`n➜  CẦN LÀM TIẾP (theo thứ tự):`n" 'Firebrick' $true
            $i = 0
            foreach ($t in $todo) {
                $i++; $lines = @(([string] $t) -split "`r?`n" | Where-Object { $_.Trim() })
                Add-Run $tb ("  $i. " + $lines[0] + "`n") 'Firebrick' $true
                foreach ($l in @($lines | Select-Object -Skip 1)) { Add-Run $tb ("       → $l`n") 'DarkOrange' }
            }
        } else { Add-Run $tb "`n✓  Không còn việc cần làm.`n" 'SeaGreen' $true }
    }
}

# ---------- các việc bấm nút (mỗi nút chọn việc theo trạng thái hiện tại $script:Ui) ----------
function Get-PortInput { $p = 0; if ([int]::TryParse($El.txtPort.Text.Trim(), [ref] $p) -and $p -ge 1 -and $p -le 65535) { return $p }; return 0 }
function Invoke-InstallClick {
    $port = Get-PortInput
    if ($port -eq 0) { [void][System.Windows.MessageBox]::Show('Cổng HTTP phải là số từ 1 đến 65535.', 'QLBH', 'OK', 'Warning'); return }
    $prod = [bool] $El.chkProd.IsChecked
    if ($prod) {
        if (-not (Confirm-Box "Chế độ production sẽ: đặt APP_ENV=production, APP_DEBUG=false, tạo tác vụ tự chạy cùng Windows và cài lịch nền.`nTiếp tục với cổng $port ?")) { return }
    }
    $flag = if ($prod) { '$true' } else { '$false' }
    Start-Action "Cài / cập nhật web (cổng $port)" "Invoke-InstallWeb -Port $port -Production $flag" 'web' "Đang cài / cập nhật web (cổng $port) ..."
}
function Copy-PhoneLink {
    $s = Get-QlbhState; $ip = @($script:Sync.Ips) | Select-Object -First 1
    if ($s -and $ip) {
        $u = "http://${ip}:$($s.port)/huong-dan.html"
        [void](Set-Clip $u)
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
        'start' { Start-Action 'Chạy web' 'Invoke-StartWeb' 'web' 'Đang mở web ...' }
        'stop' { Start-Action 'Dừng web' 'Invoke-StopWeb' 'web' 'Đang dừng web ...' }
        'conflict' { if (Confirm-Box 'Tắt chương trình đang chiếm cổng web (Apache/nginx của Laragon, IIS ...)?' 'Warning') { Start-Action 'Giải phóng cổng web' 'Release-WebPort' 'web' 'Đang giải phóng cổng web ...' } }
    }
}
function Click-MySql {
    switch ($script:Ui.MySql) {
        'install' { Start-Action 'Cài MySQL' 'Invoke-InstallMySql' 'mysql' 'Đang cài MySQL ...' }
        'start' { Start-Action 'Bật MySQL' "Invoke-MySql 'start'" 'mysql' 'Đang bật MySQL ...' }
        'stop' { if (Confirm-Box 'Dừng MySQL sẽ làm cửa hàng không bán hàng được. Chắc chắn?' 'Warning') { Start-Action 'Dừng MySQL' "Invoke-MySql 'stop'" 'mysql' 'Đang dừng MySQL ...' } }
    }
}
function Click-Https {
    switch ($script:Ui.Https) {
        'enable' { Start-Action 'Bật HTTPS' 'Enable-Https' 'https' 'Đang bật HTTPS ...' }
        'update' { Start-Action 'Cập nhật HTTPS' 'Enable-Https' 'https' 'Đang cập nhật HTTPS ...' }
        'export' { Start-Action 'Xuất chứng chỉ' 'Export-Cert' 'https' 'Đang xuất chứng chỉ ...' }
        'share' { Copy-PhoneLink }
    }
}
function Click-Remote {
    switch ($script:Ui.Remote) {
        'enable' { Start-Action 'Bật truy cập từ xa' 'Enable-RemoteAccess' 'remote' 'Đang bật truy cập từ xa ...' }
        'disable' { if (Confirm-Box 'Tắt truy cập từ xa? Điện thoại/máy ngoài cửa hàng sẽ không vào được nữa (trong cửa hàng vẫn dùng bình thường).' 'Warning') { Start-Action 'Tắt truy cập từ xa' 'Disable-RemoteAccess' 'remote' 'Đang tắt truy cập từ xa ...' } }
    }
}
function Click-Camera {
    switch ($script:Ui.Camera) {
        'install' { Start-Action 'Cài Camera AI' 'Invoke-InstallCamera' 'camera' 'Đang cài Camera AI ...' }
        'start' { Start-Action 'Chạy Camera AI' "Invoke-CameraAction 'Start'" 'camera' 'Đang chạy Camera AI ...' }
        'stop' { if (Confirm-Box 'Dừng Camera AI? Nếu nhận diện vẫn bật trong Cài đặt, hệ thống có thể tự bật lại.') { Start-Action 'Dừng Camera AI' "Invoke-CameraAction 'Stop'" 'camera' 'Đang dừng Camera AI ...' } }
        'settings' {
            Open-Browser '/settings'
            Log 'Đã mở QLBH > Cài đặt. Vào mục Camera: bật "Nhận diện khuôn mặt" và "Camera cửa", thêm camera RTSP, bấm Lưu - dịch vụ Camera AI sẽ tự chạy.' 'Black'
        }
    }
}
function Click-Laravel {
    if ($script:Ui -and $script:Ui.Log -eq 'view') { Show-Advanced; Start-Action 'Đọc lỗi mới nhất' 'Show-LastError' }
    else { $p = Join-Path $script:Root 'storage\logs\laravel.log'; if (Test-Path -LiteralPath $p) { Start-Process notepad.exe $p } else { Log 'Chưa có laravel.log (chưa có lỗi nào được ghi).' 'DarkGreen' } }
}
function Click-Doctor { Show-Advanced; Start-Action 'Kiểm tra & tự sửa lỗi' 'Invoke-Doctor' }
function Click-Next {
    if (-not $script:Next) { return }
    switch ($script:Next.Action) {
        'install-web' { Invoke-InstallClick }
        'doctor' { Click-Doctor }
        'start-web' { Start-Action 'Chạy web' 'Invoke-StartWeb' 'web' 'Đang mở web ...' }
        'start-mysql' { Start-Action 'Bật MySQL' "Invoke-MySql 'start'" 'mysql' 'Đang bật MySQL ...' }
        'enable-https' { Start-Action 'Bật / cập nhật HTTPS' 'Enable-Https' 'https' 'Đang bật HTTPS ...' }
        'export-cert' { Start-Action 'Xuất chứng chỉ' 'Export-Cert' 'https' 'Đang xuất chứng chỉ ...' }
        'release-port' { Click-Web }
    }
}

# ---------- menu Công cụ & Bảo trì (ContextMenu) ----------
function New-MenuItem([string] $Header, [scriptblock] $OnClick) {
    $mi = New-Object System.Windows.Controls.MenuItem; $mi.Header = $Header; $mi.Add_Click($OnClick); return $mi
}
function New-ToolsMenu {
    $m = New-Object System.Windows.Controls.ContextMenu
    $add = { param($h, $a) [void] $m.Items.Add((New-MenuItem $h $a)) }
    $sep = { [void] $m.Items.Add((New-Object System.Windows.Controls.Separator)) }
    & $add 'Kiểm tra & tự sửa lỗi' { Click-Doctor }
    & $add 'Xem nhật ký hệ thống' { Show-LogWindow 'all' }
    & $add 'Mở laravel.log' { Click-Laravel }
    & $sep
    & $add 'Khởi động lại web' { Start-Action 'Khởi động lại web' 'Invoke-RestartWeb' 'web' 'Đang khởi động lại web ...' }
    & $add 'Bật / tắt Queue Worker (xuất file chạy nền)' {
        $qm = Get-QueueWorkerMode
        if ($qm.Installed) { if (Confirm-Box 'Tắt Queue Worker? Xuất sản phẩm sẽ chạy trực tiếp trong web như trước (có thể làm web chậm khi xuất file lớn).') { Start-Action 'Gỡ Queue Worker' "Invoke-QueueWorker 'Remove'" 'tasks' 'Đang gỡ Queue Worker ...' } }
        else { Start-Action 'Cài Queue Worker' "Invoke-QueueWorker 'Install'" 'tasks' 'Đang cài Queue Worker ...' }
    }
    & $add 'Khởi động lại tác vụ nền' { Start-Action 'Khởi động lại tác vụ nền' 'Restart-BgTasks' 'tasks' 'Đang khởi động lại tác vụ nền ...' }
    & $sep
    & $add 'Xóa cache' { Start-Action 'Xóa cache' "Invoke-ArtisanAction 'optimize:clear'" }
    & $add 'Migrate (cập nhật cấu trúc CSDL)' { if (Confirm-Box 'Chạy migrate sẽ cập nhật cấu trúc CSDL. Nên sao lưu trước. Tiếp tục?') { Start-Action 'Migrate' "Invoke-ArtisanAction 'migrate','--force','--no-interaction'" } }
    & $add 'Sửa / cài lại MySQL (giữ dữ liệu)' { Start-Action 'Sửa / cài lại MySQL' 'Invoke-RepairMySql' 'mysql' 'Đang sửa / cài lại MySQL ...' }
    & $sep
    & $add 'Cài lại thư viện PHP (composer)' { Start-Action 'Cài lại thư viện PHP' 'Invoke-ReinstallVendor' }
    & $add 'Build lại giao diện (Node.js + npm)' { Start-Action 'Build lại giao diện' 'Invoke-RebuildFrontend' }
    & $sep
    & $add 'Xuất lại chứng chỉ cho điện thoại' { Start-Action 'Xuất chứng chỉ' 'Export-Cert' }
    & $add 'Tin cậy chứng chỉ trên máy chủ này' { Start-Action 'Tin cậy chứng chỉ' 'Trust-Local' }
    & $add 'Mở cổng tường lửa' { Start-Action 'Mở tường lửa' 'Open-Firewall; Request-Refresh' }
    & $sep
    & $add 'Gỡ tác vụ camera cũ (Camera Stack)' { if (Confirm-Box "Gỡ tác vụ cũ 'QLBH Camera Stack'? Chỉ nên gỡ nếu bạn không dùng Docker cho camera.") { Start-Action 'Gỡ tác vụ camera cũ' 'Remove-LegacyCameraStack' 'camera' 'Đang gỡ tác vụ camera cũ ...' } }
    & $add 'Mở thư mục QLBH' { Start-Process explorer.exe $script:Root }
    & $add 'Làm mới trạng thái' { foreach ($k in @($script:Sync.Comp.Keys)) { $script:Sync.Comp.Remove($k) }; Request-Refresh; Log 'Đang làm mới trạng thái ...' 'Gray' }
    return $m
}
function Show-Menu($Button) {
    $m = New-ToolsMenu
    $m.PlacementTarget = $Button; $m.Placement = 'Top'; $m.IsOpen = $true
}

# ---------- chuyển màn hình ----------
function Show-Advanced { $El.AdvView.Visibility = 'Visible'; $El.QrView.Visibility = 'Collapsed' }
function Hide-Advanced { $El.AdvView.Visibility = 'Collapsed' }
function Show-Qr {
    if (-not $script:Info) { return }
    $i = $script:Info; $opts = New-Object System.Collections.Generic.List[object]
    if ($i.Https -and $i.Ip) { $hp = if ([int] $i.HttpsPort -eq 443) { '' } else { ":$($i.HttpsPort)" }; $opts.Add([pscustomobject]@{ Label = 'HTTPS (camera / điện thoại)'; Url = "https://$($i.Ip)$hp" }) }
    if ($i.Ip -and $i.Port) { $p = if ([int] $i.Port -eq 80) { '' } else { ":$($i.Port)" }; $opts.Add([pscustomobject]@{ Label = 'Mạng nội bộ (LAN)'; Url = "http://$($i.Ip)$p" }) }
    if ($i.RemoteState -eq 'on' -and $i.RemoteUrl) { $opts.Add([pscustomobject]@{ Label = 'Truy cập từ xa'; Url = [string] $i.RemoteUrl }) }
    if ($opts.Count -eq 0) { Log 'Chưa có địa chỉ nào để tạo mã QR (web chưa chạy hoặc chưa dò được IP).' 'DarkOrange'; return }
    $script:QrOpts = $opts.ToArray()
    $cb = $El.cmbQr; $cb.Items.Clear()
    foreach ($o in $script:QrOpts) { [void] $cb.Items.Add($o.Label) }
    $cb.SelectedIndex = 0
    Update-QrImage
    $El.QrView.Visibility = 'Visible'
}
function Update-QrImage {
    $idx = $El.cmbQr.SelectedIndex; if ($idx -lt 0 -or -not $script:QrOpts) { return }
    $url = [string] $script:QrOpts[$idx].Url
    $El.txtQrUrl.Text = $url
    $vis = $null
    try { $vis = New-QrVisual $url } catch { Log ('Lỗi tạo mã QR: ' + $_.Exception.Message) 'Firebrick' }
    if ($vis) { $El.qrHost.Content = $vis } else { $El.qrHost.Content = (New-Object System.Windows.Controls.TextBlock -Property @{ Text = 'Địa chỉ quá dài để tạo mã QR. Hãy dùng nút Chép.'; TextWrapping = 'Wrap'; Foreground = (Get-Brush '#64748B'); VerticalAlignment = 'Center' }) }
}

# ---------- hiển thị: chip, thẻ dịch vụ, thẻ trạng thái ----------
function Set-Chip($Chip, $Text, [string] $Kind, [string] $Label) {
    $map = @{ ok = @('#D1FAE5', '#047857'); warn = @('#FEF3C7', '#B45309'); bad = @('#FFE4E6', '#BE123C'); off = @('#F1F5F9', '#64748B'); busy = @('#DBEAFE', '#1D4ED8') }
    $c = $map[$Kind]; if (-not $c) { $c = $map['off'] }
    $Chip.Background = Get-Brush $c[0]; $Text.Foreground = Get-Brush $c[1]; $Text.Text = $Label
}
function Get-TaskChip([string] $TaskName) {
    $t = $script:Info.Tasks
    if (-not $t -or -not $t.ContainsKey($TaskName)) { return @('off', 'Chưa cài') }
    switch ([string] $t[$TaskName]) { 'Running' { return @('ok', 'Đang chạy') } 'Ready' { return @('ok', 'Sẵn sàng') } 'Disabled' { return @('off', 'Tắt') } 'Queued' { return @('warn', 'Chờ') } default { return @('warn', [string] $t[$TaskName]) } }
}
function Update-Chips {
    if (-not $script:Info) { return }
    $map = @(@('Helper', 'QLBH Helper'), @('Cron', 'QLBH Laravel Scheduler'), @('Cam', 'QLBH Camera Intelligence'), @('Queue', 'QLBH Queue Worker'))
    foreach ($m in $map) { $r = Get-TaskChip $m[1]; Set-Chip $El["chip$($m[0])"] $El["chip$($m[0])Text"] $r[0] $r[1] }
}
function Update-Links {
    $i = $script:Info; $u = $script:Ui
    if (-not $i -or -not $u) { return }
    $webOk = ($script:SnapRows['web'] -and [string] $script:SnapRows['web'][0] -eq 'SeaGreen')
    # LAN
    if ($i.Ip -and $i.Port) {
        $p = if ([int] $i.Port -eq 80) { '' } else { ":$($i.Port)" }
        $El.lanUrl.Text = "http://$($i.Ip)$p"; $El.lanBtn.IsEnabled = $true
    } elseif ($i.Port) { $El.lanUrl.Text = "http://127.0.0.1:$($i.Port)  (chưa dò được IP mạng)"; $El.lanBtn.IsEnabled = $true }
    else { $El.lanUrl.Text = 'Chưa cài web'; $El.lanBtn.IsEnabled = $false }
    if ($webOk) { Set-Chip $El.lanChip $El.lanChipText 'ok' 'Online' } else { Set-Chip $El.lanChip $El.lanChipText 'bad' 'Offline' }
    # HTTPS
    $El.httpsBtn.IsEnabled = $true
    if (-not $u.HasState) { $El.httpsUrl.Text = '-'; Set-Chip $El.httpsChip $El.httpsChipText 'off' 'Chưa cài'; $El.httpsBtn.Content = '⚙  Bật'; $El.httpsBtn.IsEnabled = $false }
    else {
        $hp = if ([int] $i.HttpsPort -eq 443) { '' } else { ":$($i.HttpsPort)" }
        if ($i.Https -and $i.Ip) { $El.httpsUrl.Text = "https://$($i.Ip)$hp" } else { $El.httpsUrl.Text = 'Chưa bật - camera trên điện thoại cần HTTPS' }
        switch ([string] $u.Https) {
            'enable' { Set-Chip $El.httpsChip $El.httpsChipText 'off' 'Chưa bật'; $El.httpsBtn.Content = '↑  Bật' }
            'update' { Set-Chip $El.httpsChip $El.httpsChipText 'warn' 'Cần cập nhật'; $El.httpsBtn.Content = '↻  Cập nhật' }
            'export' { Set-Chip $El.httpsChip $El.httpsChipText 'warn' 'Chưa xuất chứng chỉ'; $El.httpsBtn.Content = '↑  Xuất' }
            'share' { Set-Chip $El.httpsChip $El.httpsChipText 'ok' 'Sẵn sàng'; $El.httpsBtn.Content = '⧉  Chép link' }
        }
    }
    # Truy cập từ xa
    $rs = [string] $i.RemoteState
    if ($rs -eq 'on' -and $i.RemoteUrl) { $El.remoteUrl.Text = [string] $i.RemoteUrl; $El.remoteBtn.Content = '⧉  Chép'; $El.remoteBtn.IsEnabled = $true; Set-Chip $El.remoteChip $El.remoteChipText 'ok' 'Online' }
    else {
        $El.remoteBtn.Content = '☁  Bật'; $El.remoteBtn.IsEnabled = $true
        switch ($rs) {
            'none' { $El.remoteUrl.Text = 'Chưa bật (Tailscale Funnel)'; Set-Chip $El.remoteChip $El.remoteChipText 'off' 'Tắt' }
            'login' { $El.remoteUrl.Text = 'Tailscale chưa đăng nhập'; Set-Chip $El.remoteChip $El.remoteChipText 'warn' 'Chưa đăng nhập' }
            default { $El.remoteUrl.Text = 'Funnel đang tắt'; Set-Chip $El.remoteChip $El.remoteChipText 'off' 'Tắt' }
        }
    }
}
$script:RowShown = @{}
function Update-StatusRows {
    $frames = @('◐', '◓', '◑', '◒'); $frame = $frames[$script:SpinI % 4]
    foreach ($k in @('web', 'mysql', 'camera', 'remote')) {
        $snap = $script:SnapRows[$k]
        $ov = $script:Sync.Comp[$k]
        if ($ov -and $ov.Sticky -and $snap -and $snap[0] -eq 'SeaGreen' -and ((Get-Date) - $ov.At).TotalSeconds -gt 30) { $script:Sync.Comp.Remove($k); $ov = $null }
        $color = 'RoyalBlue'; $text = 'Đang kiểm tra ...'; $spin = $true
        if ($snap) { $color = [string] $snap[0]; $text = [string] $snap[1]; $spin = $false }
        if ($ov) {
            $text = [string] $ov.Text
            switch ([string] $ov.State) {
                'checking' { $color = 'RoyalBlue'; $spin = $true }
                'working' { $color = 'RoyalBlue'; $spin = $true; $sec = [int] ((Get-Date) - $ov.Since).TotalSeconds; if ($sec -ge 3) { $text += " ($sec giây)" } }
                'error' { $color = 'Firebrick'; $spin = $false }
                'warn' { $color = 'DarkOrange'; $spin = $false }
                'ok' { $color = 'SeaGreen'; $spin = $false }
            }
        }
        elseif ($script:Sync.Checking) { $color = 'RoyalBlue'; $text = 'Đang kiểm tra lại ...'; $spin = $true }
        $El["dot_$k"].Text = $(if ($spin) { $frame } else { '●' })
        $El["dot_$k"].Foreground = Get-Brush (ConvertTo-DotHex $color)
        $sig = "$color|$text"
        if ($script:RowShown[$k] -ne $sig) {
            $script:RowShown[$k] = $sig
            $El["sub_$k"].Text = $text
            $El["sub_$k"].Foreground = Get-Brush $(if ($color -eq 'Firebrick') { '#DC2626' } else { '#64748B' })
            $El["card_$k"].ToolTip = $text + "`n(Bấm vào thẻ để xem nhật ký chi tiết)"
        }
    }
}
function Update-StateButtons {
    $u = $script:Ui; $idle = -not $script:Busy
    $keys = @('web', 'mysql', 'camera', 'remote')
    if (-not $u) {
        foreach ($k in $keys) { $El["sw_$k"].IsEnabled = $false }
        foreach ($b in @($El.btnNext, $El.btnOpenWeb, $El.btnQr, $El.httpsBtn, $El.remoteBtn, $El.lanBtn, $El.btnApply)) { $b.IsEnabled = $false }
        $El.btnDoctor.IsEnabled = $idle
        return
    }
    $on = @{ web = ($u.Web -eq 'stop'); mysql = ($u.MySql -eq 'stop'); camera = ($u.Camera -eq 'stop'); remote = ($u.Remote -eq 'disable') }
    $n = 0
    foreach ($k in $keys) { $script:SvcOn[$k] = [bool] $on[$k]; $El["sw_$k"].IsChecked = [bool] $on[$k]; if ($on[$k]) { $n++ } }
    $El.sw_web.IsEnabled = $idle; $El.sw_mysql.IsEnabled = $idle
    $El.sw_camera.IsEnabled = ($u.Camera -ne 'none') -and ($idle -or $u.Camera -eq 'settings')
    $El.sw_remote.IsEnabled = $u.HasState -and $idle -and $u.Admin
    $El.svcCount.Text = "$n/4 đang chạy"
    $El.svcCount.Foreground = Get-Brush $(if ($n -eq 4) { '#059669' } else { '#64748B' })
    $El.btnOpenWeb.IsEnabled = [bool] $u.WebOpen
    $El.btnQr.IsEnabled = [bool] $u.HasState
    $El.httpsBtn.IsEnabled = $u.HasState -and ($idle -or $u.Https -eq 'share')
    $El.remoteBtn.IsEnabled = ($idle -and $u.Admin -and $u.HasState) -or ($script:Info -and $script:Info.RemoteState -eq 'on')
    $El.btnDoctor.IsEnabled = $idle
    $El.btnApply.IsEnabled = $idle
    $El.btnApply.Content = if ($u.HasState) { '↻  Áp dụng cổng & cập nhật FrankenPHP' } else { '⚙  Cài web (FrankenPHP)' }
    $El.btnAdvLaravel.Content = if ($u.Log -eq 'view') { "⚠  Xem lỗi mới nhất ($($u.ErrCount))" } else { 'Mở laravel.log' }
    $El.btnNext.IsEnabled = $idle -and $script:Next -and ($script:Next.Action -ne 'none')
}
# Thẻ trạng thái tổng quát: xanh = ổn, vàng = cần chú ý, đỏ = web/MySQL đang dừng, xanh dương = đang xử lý.
function Set-Hero([string] $Kind, [string] $Icon, [string] $Title, [string] $Sub) {
    $map = @{ ok = @('#ECFDF5', '#A7F3D0', '#10B981'); warn = @('#FFFBEB', '#FDE68A', '#F59E0B'); bad = @('#FEF2F2', '#FECACA', '#EF4444'); busy = @('#EFF6FF', '#BFDBFE', '#3B82F6') }
    $c = $map[$Kind]
    $El.StatusCard.Background = Get-Brush $c[0]; $El.StatusCard.BorderBrush = Get-Brush $c[1]; $El.StatusIconBg.Background = Get-Brush $c[2]
    $El.StatusIcon.Text = $Icon; $El.StatusTitle.Text = $Title; $El.StatusSub.Text = $Sub
    $dotColor = @{ ok = '#10B981'; warn = '#F59E0B'; bad = '#EF4444'; busy = '#3B82F6' }[$Kind]
    $El.footDot.Foreground = Get-Brush $dotColor
}
function Update-Hero {
    $u = $script:Ui; $n = $script:Next
    $webOk = ($script:SnapRows['web'] -and [string] $script:SnapRows['web'][0] -eq 'SeaGreen')
    $dbOk = ($script:SnapRows['mysql'] -and [string] $script:SnapRows['mysql'][0] -eq 'SeaGreen')
    $detail = ''
    if ($script:Busy) { Set-Hero 'busy' '⟳' ("Đang xử lý: " + $script:BusyTitle) 'Vui lòng chờ, cửa sổ vẫn dùng được bình thường.'; $El.txtFooter.Text = 'Đang xử lý ...' }
    elseif (-not $u) { Set-Hero 'busy' '…' 'Đang kiểm tra hệ thống ...' 'Vui lòng chờ trong giây lát.'; $El.txtFooter.Text = 'Đang kiểm tra ...' }
    elseif (-not $u.HasState) { Set-Hero 'warn' '!' 'Chưa cài web server' $(if ($n) { [string] $n.Title } else { '' }); $El.txtFooter.Text = 'Chưa cài đặt' }
    elseif ($webOk -and $dbOk) {
        $remoteOn = ($script:Info -and $script:Info.RemoteState -eq 'on')
        $sub = if ($remoteOn) { 'Sẵn sàng bán hàng tại quầy và truy cập từ xa qua Internet.' } else { 'Đang chạy mạng nội bộ (LAN). Truy cập từ xa đang tắt.' }
        if ($n -and $n.Level -ne 'ok') { $sub = 'Gợi ý: ' + [string] $n.Title }
        Set-Hero 'ok' '✓' 'Hệ thống đang hoạt động bình thường' $sub
        $El.txtFooter.Text = "Sẵn sàng • Cổng HTTP $($script:Info.Port)"
    }
    else {
        $missing = @(); if (-not $webOk) { $missing += 'Web Server' }; if (-not $dbOk) { $missing += 'MySQL' }
        $kind = if ($script:LastOverall -eq 'Firebrick') { 'bad' } else { 'warn' }
        Set-Hero $kind '!' ('Trang bán hàng đang tạm dừng (' + ($missing -join ' & ') + ')') $(if ($n) { [string] $n.Title } else { 'Nhân viên chưa vào được phần mềm.' })
        $El.txtFooter.Text = 'Cần xử lý dịch vụ cốt lõi'
    }
    if ($u -and $n -and $n.Level -ne 'ok' -and -not $script:Busy) {
        $El.StatusDetail.Text = (([string] $n.Steps) -replace "`r`n", "`n"); $El.StatusDetail.Visibility = 'Visible'
    } else { $El.StatusDetail.Visibility = 'Collapsed' }
    if ($u -and $n -and $n.Level -ne 'ok' -and $n.Action -ne 'none') { $El.btnNext.Visibility = 'Visible' } else { $El.btnNext.Visibility = 'Collapsed' }
}

# ---------- cửa sổ Nhật ký ----------
$script:LogFilter = 'all'; $script:LogOnlyBad = $false; $script:LogLastSeq = 0; $script:logWin = $null; $script:LEl = @{}
function Test-EntryVisible($e) {
    if ($script:LogFilter -ne 'all' -and $e.Comp -ne $script:LogFilter) { return $false }
    if ($script:LogOnlyBad -and $e.Level -ne 'Lỗi' -and $e.Level -ne 'Cảnh báo') { return $false }
    return $true
}
function Update-LogCount { $script:LEl.lblLogCount.Text = ('{0} dòng' -f $script:LEl.lvLog.Items.Count) }
function Scroll-LogEnd { $lv = $script:LEl.lvLog; if ($lv.Items.Count -gt 0) { $lv.ScrollIntoView($lv.Items[$lv.Items.Count - 1]) } }
function Rebuild-LogRows {
    if (-not $script:logWin) { return }
    $lv = $script:LEl.lvLog; $lv.Items.Clear()
    foreach ($e in @($script:History | Where-Object { Test-EntryVisible $_ } | Select-Object -Last 3000)) { [void] $lv.Items.Add($e) }
    $script:LogLastSeq = $script:HistSeq
    Update-LogCount; Scroll-LogEnd
}
function Refresh-LogWindow {
    if (-not $script:logWin -or -not $script:logWin.IsVisible) { return }
    $new = @($script:History | Where-Object { $_.Seq -gt $script:LogLastSeq })
    if ($new.Count -eq 0) { return }
    foreach ($e in $new) { if (Test-EntryVisible $e) { [void] $script:LEl.lvLog.Items.Add($e) } }
    $script:LogLastSeq = $script:HistSeq
    Update-LogCount; Scroll-LogEnd
}
function Show-LogDetail {
    $tb = $script:LEl.txtDetail; $tb.Text = ''
    $e = $script:LEl.lvLog.SelectedItem
    if (-not $e) { return }
    $sb = New-Object System.Text.StringBuilder
    if ($e.OpId -gt 0) {
        [void] $sb.AppendLine(("Tác vụ: {0}   (toàn bộ nhật ký của tác vụ này)" -f $e.OpTitle))
        foreach ($x in $script:History) {
            if ($x.OpId -ne $e.OpId) { continue }
            $mark = if ($x.Seq -eq $e.Seq) { '►' } else { ' ' }
            [void] $sb.AppendLine(("{0} {1}  {2}" -f $mark, $x.TimeText, $x.Text))
        }
    } else {
        [void] $sb.AppendLine(("{0}  |  {1}  |  {2}" -f $e.Time.ToString('yyyy-MM-dd HH:mm:ss'), $e.CompLabel, $e.Level))
        [void] $sb.AppendLine([string] $e.Text)
    }
    $tb.Text = $sb.ToString()
}
function Initialize-LogWindow {
    $w = New-XamlWindow $script:LogXaml
    foreach ($nm in @('cmbComp', 'chkBad', 'btnLogCopy', 'btnLogFile', 'btnLogClear', 'lblLogCount', 'lvLog', 'txtDetail')) { $script:LEl[$nm] = $w.FindName($nm) }
    $L = $script:LEl
    $w.Height = [Math]::Min(660, $wa.Height - 40); $w.Width = [Math]::Min(1000, $wa.Width - 40)
    foreach ($kv in $script:CompLabels.GetEnumerator()) { [void] $L.cmbComp.Items.Add($kv.Value) }
    $L.cmbComp.SelectedIndex = 0
    $L.lvLog.Add_SelectionChanged({ Show-LogDetail })
    $L.cmbComp.Add_SelectionChanged({ $i = $script:LEl.cmbComp.SelectedIndex; if ($i -ge 0) { $script:LogFilter = @($script:CompLabels.Keys)[$i]; Rebuild-LogRows } })
    $L.chkBad.Add_Click({ $script:LogOnlyBad = [bool] $script:LEl.chkBad.IsChecked; Rebuild-LogRows })
    $L.btnLogCopy.Add_Click({
        $sb = New-Object System.Text.StringBuilder
        foreach ($e in $script:LEl.lvLog.Items) { [void] $sb.AppendLine(('{0:yyyy-MM-dd HH:mm:ss} [{1}] [{2}] {3}' -f $e.Time, $e.Comp, $e.Level, $e.Text)) }
        if ($sb.Length) { [void](Set-Clip $sb.ToString()); Log 'Đã chép nhật ký đang xem vào clipboard.' 'DarkGreen' }
    })
    $L.btnLogFile.Add_Click({ if (Test-Path -LiteralPath $script:HistFile) { Start-Process notepad.exe $script:HistFile } else { Log 'Chưa có file nhật ký.' 'Gray' } })
    $L.btnLogClear.Add_Click({ $script:LEl.lvLog.Items.Clear(); $script:LEl.txtDetail.Text = ''; $script:LogLastSeq = $script:HistSeq; Update-LogCount })
    # đóng cửa sổ = ẩn đi (giữ nguyên lịch sử)
    $w.Add_Closing({ param($s, $e) if (-not $script:Quit) { $e.Cancel = $true; $script:logWin.Hide() } })
    $script:logWin = $w
}
function Show-LogWindow([string] $Comp = 'all') {
    if (-not $script:logWin) { Initialize-LogWindow }
    $keys = @($script:CompLabels.Keys); $idx = [Array]::IndexOf($keys, $Comp); if ($idx -lt 0) { $idx = 0 }
    $script:LogFilter = $keys[$idx]
    $script:LEl.cmbComp.SelectedIndex = $idx
    Rebuild-LogRows
    if (-not $script:logWin.IsVisible) { $script:logWin.Show() }
    if ($script:logWin.WindowState -eq 'Minimized') { $script:logWin.WindowState = 'Normal' }
    [void] $script:logWin.Activate()
    if ($script:LEl.lvLog.Items.Count -gt 0) { $script:LEl.lvLog.SelectedIndex = $script:LEl.lvLog.Items.Count - 1 }
}

# ---------- khay hệ thống ----------
$script:notify = New-Object System.Windows.Forms.NotifyIcon
$script:notify.Icon = New-DotIcon 'Gray'; $script:notify.Text = 'QLBH Server Manager'; $script:notify.Visible = $true
function Show-Main { $win.Show(); $win.WindowState = 'Normal'; [void] $win.Activate() }
function Exit-App {
    $script:Quit = $true; $script:notify.Visible = $false
    try { if ($script:logWin) { $script:logWin.Close() } } catch { }
    $script:App.Shutdown()
}
function Hide-ToTray {
    $win.Hide()
    if (-not $script:BalloonShown) { $script:BalloonShown = $true; $script:notify.ShowBalloonTip(3000, 'QLBH Manager', 'Đang chạy ở khay hệ thống. Bấm đúp biểu tượng để mở lại; chuột phải > Thoát để đóng hẳn. Web vẫn chạy bình thường.', 'Info') }
}
$trayMenu = New-Object System.Windows.Forms.ContextMenuStrip
[void] $trayMenu.Items.Add('Mở cửa sổ QLBH Manager', $null, { Show-Main })
[void] $trayMenu.Items.Add('Mở trang web', $null, { Open-Browser '/' })
[void] $trayMenu.Items.Add('Khởi động lại web', $null, { Start-Action 'Khởi động lại web' 'Invoke-RestartWeb' 'web' 'Đang khởi động lại web ...' })
[void] $trayMenu.Items.Add('-')
[void] $trayMenu.Items.Add('Thoát (web vẫn chạy)', $null, { Exit-App })
$script:notify.ContextMenuStrip = $trayMenu
$script:notify.Add_DoubleClick({ Show-Main })

# ---------- gắn sự kiện giao diện ----------
$El.HeaderBar.Add_MouseLeftButtonDown({ try { $script:win.DragMove() } catch { } })
$El.btnMin.Add_Click({ Hide-ToTray })
$El.btnClose.Add_Click({ Hide-ToTray })
$El.btnAdvanced.Add_Click({ Show-Advanced })
$El.btnAdvBack.Add_Click({ Hide-Advanced })
$El.btnAdvClose.Add_Click({ Hide-Advanced })
$El.btnTools.Add_Click({ Show-Menu $script:El.btnTools })
$El.btnAdvMaint.Add_Click({ Show-Menu $script:El.btnAdvMaint })
$El.btnNext.Add_Click({ Click-Next })
$El.btnOpenWeb.Add_Click({ Open-Browser '/' })
$El.btnQr.Add_Click({ Show-Qr })
$El.btnQrClose.Add_Click({ $script:El.QrView.Visibility = 'Collapsed' })
$El.cmbQr.Add_SelectionChanged({ Update-QrImage })
$El.btnQrCopy.Add_Click({ if (Set-Clip $script:El.txtQrUrl.Text) { Log ('Đã chép: ' + $script:El.txtQrUrl.Text) 'DarkGreen' } })
$El.lanBtn.Add_Click({ $t = $script:El.lanUrl.Text; if ($t -match '^https?://\S+') { [void](Set-Clip $Matches[0]); Log ('Đã chép: ' + $Matches[0]) 'DarkGreen' } })
$El.httpsBtn.Add_Click({ Click-Https })
$El.remoteBtn.Add_Click({
    if ($script:Info -and $script:Info.RemoteState -eq 'on' -and $script:Info.RemoteUrl) { [void](Set-Clip ([string] $script:Info.RemoteUrl)); Log ('Đã chép: ' + $script:Info.RemoteUrl) 'DarkGreen' }
    else { Click-Remote }
})
$El.btnDoctor.Add_Click({ Click-Doctor })
$El.btnAdvLog.Add_Click({ Show-LogWindow 'all' })
$El.btnAdvLaravel.Add_Click({ Click-Laravel })
$El.btnApply.Add_Click({ Invoke-InstallClick })
$El.chkProd.Add_Click({
    $p = Get-PortInput
    if ($script:El.chkProd.IsChecked -and $p -eq 8080) { $script:El.txtPort.Text = '80' } elseif (-not $script:El.chkProd.IsChecked -and $p -eq 80) { $script:El.txtPort.Text = '8080' }
})
foreach ($k in @('web', 'mysql', 'camera', 'remote')) {
    $El["sw_$k"].Tag = $k; $El["card_$k"].Tag = $k
    # Công tắc: giữ nguyên trạng thái hiển thị, việc thật chạy ở luồng nền rồi trạng thái tự cập nhật theo kết quả dò.
    $El["sw_$k"].Add_Click({ param($s, $e)
        $key = [string] $s.Tag
        $s.IsChecked = [bool] $script:SvcOn[$key]
        if (-not $script:Ui) { return }
        switch ($key) { 'web' { Click-Web } 'mysql' { Click-MySql } 'camera' { Click-Camera } 'remote' { Click-Remote } }
    })
    $El["card_$k"].Add_MouseLeftButtonUp({ param($s, $e) Show-LogWindow ([string] $s.Tag) })
}
$win.Add_Closing({ param($s, $e) if (-not $script:Quit) { $e.Cancel = $true; Hide-ToTray } })

# ---------- vòng lặp giao diện (nhẹ: chỉ đọc kết quả từ luồng nền) ----------
# ---------- Tự khởi chạy (chỉ chạy khi được tích trong Nâng cao) ----------
$script:SettingsFile = Join-Path $env:ProgramData 'QLBH\manager-settings.json'
$script:Settings = [pscustomobject]@{ AutoStartServices = $false; AutoOpenWeb = $false; AutoQr = $false }
$script:AutoState = 'new'; $script:AutoDeadline = $null
function Load-ManagerSettings {
    try {
        if (Test-Path -LiteralPath $script:SettingsFile) {
            $j = Get-Content -LiteralPath $script:SettingsFile -Raw | ConvertFrom-Json
            foreach ($k in @('AutoStartServices', 'AutoOpenWeb', 'AutoQr')) { if ($null -ne $j.$k) { $script:Settings.$k = [bool] $j.$k } }
        }
    } catch { }
    $script:El.chkAutoSvc.IsChecked = $script:Settings.AutoStartServices
    $script:El.chkAutoWeb.IsChecked = $script:Settings.AutoOpenWeb
    $script:El.chkAutoQr.IsChecked = $script:Settings.AutoQr
    $script:El.chkAutoWin.IsChecked = [bool] (Get-ScheduledTask -TaskName 'QLBH Manager' -ErrorAction SilentlyContinue)
}
function Save-ManagerSettings {
    $script:Settings.AutoStartServices = [bool] $script:El.chkAutoSvc.IsChecked
    $script:Settings.AutoOpenWeb = [bool] $script:El.chkAutoWeb.IsChecked
    $script:Settings.AutoQr = [bool] $script:El.chkAutoQr.IsChecked
    try {
        $dir = Split-Path -Parent $script:SettingsFile
        if (-not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
        [IO.File]::WriteAllText($script:SettingsFile, ($script:Settings | ConvertTo-Json), [Text.UTF8Encoding]::new($false))
    } catch { Log ('Không lưu được cài đặt tự khởi chạy: ' + $_.Exception.Message) 'Firebrick' }
}
function Set-ManagerAutoStartTask([bool] $On) {
    $name = 'QLBH Manager'
    if (-not $On) { Unregister-ScheduledTask -TaskName $name -Confirm:$false -ErrorAction SilentlyContinue; return }
    $bat = Join-Path $script:Root 'QLBH-Manager.bat'
    if (-not (Test-Path -LiteralPath $bat)) { throw "Không thấy file $bat" }
    $user = "$env:USERDOMAIN\$env:USERNAME"
    $action = New-ScheduledTaskAction -Execute 'cmd.exe' -Argument ('/c ""{0}" -Background"' -f $bat) -WorkingDirectory $script:Root
    $trigger = New-ScheduledTaskTrigger -AtLogOn -User $user
    $trigger.Delay = 'PT20S'
    $principal = New-ScheduledTaskPrincipal -UserId $user -LogonType Interactive -RunLevel Highest
    $settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit ([TimeSpan]::Zero) -MultipleInstances IgnoreNew
    Register-ScheduledTask -TaskName $name -Action $action -Trigger $trigger -Principal $principal -Settings $settings -Force | Out-Null
}
# Chạy một lần sau khi Manager dò xong trạng thái: bật dịch vụ -> chờ web sẵn sàng -> mở trang / hiện QR.
function Invoke-AutoRun {
    if ($script:AutoState -eq 'done' -or -not $script:Ui -or -not $script:Info -or $script:Busy) { return }
    $cfg = $script:Settings; $u = $script:Ui
    if ($script:AutoState -eq 'new') {
        $script:AutoState = 'wait'; $script:AutoDeadline = (Get-Date).AddMinutes(3)
        if ($cfg.AutoStartServices) {
            $cmds = @()
            if ($u.MySql -eq 'start') { $cmds += "Invoke-MySql 'start'" }
            if ($u.Web -eq 'start') { $cmds += 'Invoke-StartWeb' }
            if ($u.Camera -eq 'start') { $cmds += "Invoke-CameraAction 'Start'" }
            if ($cmds.Count -gt 0) { Start-Action 'Tự khởi động dịch vụ' ($cmds -join '; ') '' 'Đang khởi động dịch vụ ...'; return }
        }
    }
    if (($cfg.AutoOpenWeb -or $cfg.AutoQr) -and -not $u.WebOpen -and (Get-Date) -lt $script:AutoDeadline) { return }
    $script:AutoState = 'done'
    if (-not $u.WebOpen) { return }
    if ($cfg.AutoOpenWeb) { Open-Browser '/' }
    if ($cfg.AutoQr -and -not $script:Background) { Show-Main; Show-Qr }
}
$El.chkAutoWin.Add_Click({
    $want = [bool] $script:El.chkAutoWin.IsChecked
    try {
        if (-not (Test-QlbhAdmin)) { throw 'Cần mở Manager bằng quyền Administrator (QLBH-Manager.bat).' }
        Set-ManagerAutoStartTask $want
        if ($want) { Log 'Đã bật: QLBH Manager sẽ tự chạy (ẩn dưới khay) mỗi khi đăng nhập Windows.' 'DarkGreen' } else { Log 'Đã tắt tự chạy QLBH Manager cùng Windows.' 'DarkGreen' }
    } catch {
        $script:El.chkAutoWin.IsChecked = -not $want
        Log ('Không đổi được tự chạy cùng Windows: ' + $_.Exception.Message) 'Firebrick'
    }
})
foreach ($n in @('chkAutoSvc', 'chkAutoWeb', 'chkAutoQr')) { $El[$n].Add_Click({ Save-ManagerSettings }) }

$uiTimer = New-Object System.Windows.Threading.DispatcherTimer
$uiTimer.Interval = [TimeSpan]::FromMilliseconds(250)
$uiTimer.Add_Tick({
    try {
        Drain-Log
        $script:SpinI++
        try { Update-StatusRows } catch { }
        try { Update-StepsPanel } catch { }
        if ($script:Current -and $script:Current.Handle.IsCompleted) { Complete-Action }
        $st = $script:Sync.Status
        if ($st -and $st.Stamp -ne $script:LastStamp) {
            $script:LastStamp = $st.Stamp
            foreach ($k in $st.Rows.Keys) { $script:SnapRows[$k] = $st.Rows[$k] }
            $script:Ui = $st.Ui; $script:Next = $st.Next; $script:Info = $st.Info; $script:LastOverall = [string] $st.Overall
            if ($st.Overall -ne $script:LastIconColor) {
                $script:LastIconColor = $st.Overall
                $script:notify.Icon = New-DotIcon $st.Overall
            }
            $tip = [string] $st.Tip; if ($tip.Length -gt 60) { $tip = $tip.Substring(0, 60) }
            $script:notify.Text = $tip
            Update-StateButtons; Update-Links; Update-Chips; Update-Hero
        }
        Invoke-AutoRun
    } catch { }
})
$win.Add_Loaded({
    if (-not (Test-QlbhAdmin)) { $script:win.Title += ' (quyền thường - một số nút cần Administrator, hãy mở bằng QLBH-Manager.bat)' }
    $s = Get-QlbhState; if ($s) { $script:El.txtPort.Text = [string] [int] $s.port }
    Update-StateButtons; Update-Hero
    Load-ManagerSettings
    Log 'QLBH Server Manager sẵn sàng. Bấm vào một thẻ dịch vụ (hoặc Nâng cao > Nhật ký hệ thống) để xem chi tiết tác vụ và lỗi. Thu nhỏ hoặc đóng cửa sổ sẽ chuyển xuống khay hệ thống.' 'Black'
    $script:StatusWorker = New-Worker 'try { [void](Ensure-QlbhHelper) } catch { Log (''Lỗi tự cài trợ giúp: '' + $_.Exception.Message) ''Firebrick'' }; while ($Sync.Run) { try { $ex = $Sync.Explicit; $Sync.Explicit = $false; if ($ex) { $Sync.Checking = $true }; $Sync.Status = Get-StatusSnapshot; $Sync.Checking = $false } catch { $Sync.Checking = $false; $m = $_.Exception.Message; if ($m -ne $script:LastStatusErr) { $script:LastStatusErr = $m; Log (''Lỗi cập nhật trạng thái: '' + $m) ''Firebrick'' } }; for ($i = 0; $i -lt 20 -and $Sync.Run -and -not $Sync.Refresh; $i++) { Start-Sleep -Milliseconds 250 }; $Sync.Refresh = $false }'
    $uiTimer.Start()
    if ($script:Background) {
        Hide-ToTray
        $wa = [System.Windows.SystemParameters]::WorkArea
        $script:win.Left = $wa.Left + [Math]::Max(0, ($wa.Width - $script:win.ActualWidth) / 2)
        $script:win.Top = $wa.Top + [Math]::Max(0, ($wa.Height - $script:win.ActualHeight) / 2)
        $script:win.ShowInTaskbar = $true; $script:win.ShowActivated = $true
    }
})

try { [void] $script:App.Run($win) }
catch { [void][System.Windows.MessageBox]::Show("QLBH Manager gặp lỗi:`n$($_.Exception.Message)", 'QLBH', 'OK', 'Error') }
finally {
    $uiTimer.Stop(); $script:Sync.Run = $false
    try { $script:notify.Visible = $false; $script:notify.Dispose() } catch { }
    try { $script:Mutex.ReleaseMutex() } catch { }
}
