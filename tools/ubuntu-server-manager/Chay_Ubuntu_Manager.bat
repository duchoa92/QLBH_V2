@echo off
chcp 65001 >nul
cd /d "%~dp0"
python -c "import paramiko" 2>nul || pip install paramiko
start "" pythonw ubuntu_manager.py
