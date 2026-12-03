@echo off
chcp 65001 >nul
cd /d "%~dp0"
net session >nul 2>&1
if %errorlevel% neq 0 (
    powershell -NoProfile -Command "Start-Process -FilePath '%~f0' -Verb RunAs"
    exit /b
)
rem Windows PowerShell 5.1 doc file .ps1 thieu BOM nhu ANSI -> hong tieng Viet -> loi cu phap. Tu them BOM.
powershell -NoProfile -ExecutionPolicy Bypass -Command "Get-ChildItem -LiteralPath '%~dp0scripts','%~dp0deploy' -Recurse -Filter *.ps1 -ErrorAction SilentlyContinue | ForEach-Object { $b=[IO.File]::ReadAllBytes($_.FullName); $hasBom=($b.Length -ge 3 -and $b[0] -eq 239 -and $b[1] -eq 187 -and $b[2] -eq 191); if(-not $hasBom -and ([Text.Encoding]::UTF8.GetString($b) -match '[^\x00-\x7F]')){ [IO.File]::WriteAllBytes($_.FullName,[byte[]](239,187,191)+$b) } }"
start "" powershell.exe -NoProfile -STA -ExecutionPolicy Bypass -WindowStyle Hidden -File "%~dp0scripts\qlbh-manager-gui.ps1" %*
