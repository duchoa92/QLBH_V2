@echo off
chcp 65001 >nul
setlocal
cd /d "%~dp0"
powershell.exe -NoProfile -STA -ExecutionPolicy Bypass -File "%~dp0scripts\build-release-packages.ps1" %*
set "buildExitCode=%ERRORLEVEL%"
if not "%buildExitCode%"=="0" (
  echo.
  echo Tao bo cai that bai. Hay xem dong loi ben tren.
  pause
)
exit /b %buildExitCode%
