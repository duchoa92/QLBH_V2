#define ProductName "QLBH Server"
#define ProductVersion "1.0.0"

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
Uninstallable=no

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
Source: "..\..\resources\*"; DestDir: "{app}\resources"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\..\routes\*"; DestDir: "{app}\routes"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\..\scripts\*"; DestDir: "{app}\scripts"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\..\camera-intelligence\app\*"; DestDir: "{app}\camera-intelligence\app"; Excludes: "__pycache__\*,*.pyc"; Flags: recursesubdirs createallsubdirs ignoreversion; Tasks: camera
Source: "..\..\camera-intelligence\models\*"; DestDir: "{app}\camera-intelligence\models"; Flags: recursesubdirs createallsubdirs ignoreversion; Tasks: camera
Source: "..\..\camera-intelligence\requirements.txt"; DestDir: "{app}\camera-intelligence"; Tasks: camera
Source: "..\..\camera-intelligence\config.example.yaml"; DestDir: "{app}\camera-intelligence"; Tasks: camera
Source: "..\..\camera-intelligence\run-windows.ps1"; DestDir: "{app}\camera-intelligence"; Tasks: camera
Source: "..\..\tests\*"; DestDir: "{app}\tests"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\..\artisan"; DestDir: "{app}"
Source: "..\..\composer.json"; DestDir: "{app}"
Source: "..\..\composer.lock"; DestDir: "{app}"
Source: "..\..\package.json"; DestDir: "{app}"
Source: "..\..\package-lock.json"; DestDir: "{app}"
Source: "..\..\postcss.config.js"; DestDir: "{app}"
Source: "..\..\tailwind.config.js"; DestDir: "{app}"
Source: "..\..\vite.config.js"; DestDir: "{app}"
Source: "..\..\phpunit.xml"; DestDir: "{app}"
Source: "..\..\.env.example"; DestDir: "{app}"
Source: "..\..\docs\CAI-DAT-WINDOWS.md"; DestDir: "{app}\docs"; DestName: "HUONG-DAN-WINDOWS.md"
[Icons]
Name: "{group}\Mở QLBH Setup"; Filename: "{app}\scripts\mo-cai-dat-windows.bat"; WorkingDir: "{app}"

[Run]
Filename: "powershell.exe"; Parameters: "-NoProfile -ExecutionPolicy Bypass -File ""{app}\scripts\install-windows.ps1"" {code:InstallerOptions}"; WorkingDir: "{app}"; Flags: postinstall waituntilterminated; Description: "Cài runtime và cấu hình QLBH"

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
