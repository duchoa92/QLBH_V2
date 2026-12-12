#define ProductName "QLBH Server"
#ifndef ProductVersion
  #define ProductVersion "1.0.0"
#endif

#define FrankenPhpVersion "1.13.6"
#define MySqlVersion "8.4.3"

; Gói offline (scripts\build-offline-bundle.ps1) và giao diện build sẵn phải có trước khi biên dịch bộ cài.
#if !FileExists(SourcePath + "..\..\public\build\manifest.json")
  #error "Chua co public\build. Chay 'npm ci' va 'npm run build' (hoac scripts\build-release-packages.ps1) truoc khi dong goi."
#endif
#if !FileExists(SourcePath + "..\..\offline\frankenphp-v" + FrankenPhpVersion + ".zip")
  #error "Thieu offline\frankenphp-v<ban>.zip. Chay scripts\build-offline-bundle.ps1 truoc."
#endif
#if !FileExists(SourcePath + "..\..\offline\mysql-" + MySqlVersion + "-winx64.zip")
  #error "Thieu offline\mysql-<ban>-winx64.zip. Chay scripts\build-offline-bundle.ps1 truoc."
#endif
#if !FileExists(SourcePath + "..\..\offline\vendor.zip")
  #error "Thieu offline\vendor.zip. Chay scripts\build-offline-bundle.ps1 truoc."
#endif
#if !FileExists(SourcePath + "..\..\offline\vc_redist.x64.exe")
  #error "Thieu offline\vc_redist.x64.exe. Chay scripts\build-offline-bundle.ps1 truoc."
#endif
#if !FileExists(SourcePath + "..\..\offline\cacert.pem")
  #error "Thieu offline\cacert.pem. Chay scripts\build-offline-bundle.ps1 truoc."
#endif

[Setup]
AppId={{C294637F-EBC0-48C1-BCA9-202611300001}
AppName={#ProductName}
AppVersion={#ProductVersion}
DefaultDirName=C:\QLBH
DisableDirPage=yes
DefaultGroupName=QLBH Server
OutputDir=..\..\dist
OutputBaseFilename=QLBH-Setup
Compression=lzma2/ultra64
SolidCompression=yes
WizardStyle=modern
PrivilegesRequired=admin
ArchitecturesInstallIn64BitMode=x64
Uninstallable=yes
SetupIconFile=..\qlbh.ico

[Tasks]
Name: "funnel"; Description: "Cài đặt truy cập từ xa qua HTTPS (Tailscale Funnel)"; GroupDescription: "Tùy chọn máy chủ:"; Flags: unchecked
Name: "camera"; Description: "Cài nền tảng camera cửa"; GroupDescription: "Tùy chọn máy chủ:"; Flags: unchecked

[Files]
Source: "..\..\app\*"; DestDir: "{app}\app"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\..\bootstrap\*"; DestDir: "{app}\bootstrap"; Excludes: "cache\*"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\..\config\*"; DestDir: "{app}\config"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\..\database\*"; DestDir: "{app}\database"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\..\deploy\*"; DestDir: "{app}\deploy"; Excludes: "windows-installer\*"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\..\lang\*"; DestDir: "{app}\lang"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\..\public\*"; DestDir: "{app}\public"; Excludes: "hot"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\..\resources\*"; DestDir: "{app}\resources"; Excludes: "js\*,css\*"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\..\offline\*"; DestDir: "{app}\offline"; Excludes: "camera\*"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\..\offline\camera\*"; DestDir: "{app}\offline\camera"; Flags: recursesubdirs createallsubdirs ignoreversion skipifsourcedoesntexist; Tasks: camera
Source: "..\..\routes\*"; DestDir: "{app}\routes"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\..\scripts\*"; DestDir: "{app}\scripts"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\..\camera-intelligence\app\*"; DestDir: "{app}\camera-intelligence\app"; Excludes: "__pycache__\*,*.pyc"; Flags: recursesubdirs createallsubdirs ignoreversion; Tasks: camera
Source: "..\..\camera-intelligence\models\*"; DestDir: "{app}\camera-intelligence\models"; Flags: recursesubdirs createallsubdirs ignoreversion skipifsourcedoesntexist; Tasks: camera
Source: "..\..\camera-intelligence\requirements.txt"; DestDir: "{app}\camera-intelligence"; Tasks: camera
Source: "..\..\camera-intelligence\config.example.yaml"; DestDir: "{app}\camera-intelligence"; Tasks: camera
Source: "..\..\camera-intelligence\run-windows.ps1"; DestDir: "{app}\camera-intelligence"; Tasks: camera
Source: "..\..\artisan"; DestDir: "{app}"
Source: "..\..\composer.json"; DestDir: "{app}"
Source: "..\..\composer.lock"; DestDir: "{app}"
Source: "..\..\.env.example"; DestDir: "{app}"
Source: "..\..\QLBH-Manager.bat"; DestDir: "{app}"; Flags: ignoreversion
Source: "..\..\docs\HUONG-DAN-WINDOWS.html"; DestDir: "{app}\docs"; Flags: ignoreversion
[Icons]
; Lối tắt ngoài màn hình (Desktop, dùng chung mọi tài khoản): tạo ngay khi cài xong.
Name: "{commondesktop}\QLBH Manager"; Filename: "{app}\QLBH-Manager.bat"; WorkingDir: "{app}"; IconFilename: "{app}\deploy\qlbh.ico"; Comment: "Quản lý dịch vụ QLBH (web, database, camera)"
; Menu Start
Name: "{group}\QLBH Manager"; Filename: "{app}\QLBH-Manager.bat"; WorkingDir: "{app}"; IconFilename: "{app}\deploy\qlbh.ico"
Name: "{group}\Hướng dẫn cài đặt"; Filename: "{app}\docs\HUONG-DAN-WINDOWS.html"
Name: "{group}\Mở QLBH Setup"; Filename: "{app}\scripts\mo-cai-dat-windows.bat"; WorkingDir: "{app}"

[INI]
; Lối tắt mở website QLBH (cổng 80) ngoài màn hình.
Filename: "{commondesktop}\QLBH (mở website).url"; Section: "InternetShortcut"; Key: "URL"; String: "http://localhost/"
Filename: "{commondesktop}\QLBH (mở website).url"; Section: "InternetShortcut"; Key: "IconFile"; String: "{app}\deploy\qlbh.ico"
Filename: "{commondesktop}\QLBH (mở website).url"; Section: "InternetShortcut"; Key: "IconIndex"; String: "0"

[Run]
Filename: "powershell.exe"; Parameters: "-NoProfile -ExecutionPolicy Bypass -File ""{app}\scripts\install-windows.ps1"" {code:InstallerOptions}"; WorkingDir: "{app}"; Flags: postinstall waituntilterminated; Description: "Cài runtime và cấu hình QLBH"

[UninstallRun]
Filename: "powershell.exe"; Parameters: "-NoProfile -ExecutionPolicy Bypass -File ""{app}\scripts\uninstall-windows.ps1"""; Flags: runhidden waituntilterminated; RunOnceId: "QLBHCleanup"

[UninstallDelete]
; Dữ liệu người dùng đã được chuyển ra ngoài {app} bởi uninstall-windows.ps1.
Type: filesandordirs; Name: "{app}"

[Code]
function InstallerOptions(Param: String): String;
begin
  Result := '-Port 80 -InstallStartupTask -Production -SkipStaticIp -SkipCamera';
  if WizardIsTaskSelected('funnel') then
    Result := '-Port 80 -InstallStartupTask -Production -SkipStaticIp -SkipCamera -EnableFunnel';
  if WizardIsTaskSelected('camera') then begin
    StringChangeEx(Result, '-SkipCamera', '', True);
  end;
end;
