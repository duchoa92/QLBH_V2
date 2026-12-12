@echo off
chcp 65001 >nul
cd /d "%~dp0"
pip install paramiko pyinstaller
pyinstaller --onefile --windowed --name QLBH-Manager --add-data "manager_ui.html;." ubuntu_manager.py
echo.
echo Xong! File nam o: dist\QLBH-Manager.exe
pause
