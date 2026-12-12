@echo off
chcp 65001 >nul
setlocal
call "%~dp0tools\ubuntu-server-manager\Chay_Ubuntu_Manager.bat" %*
