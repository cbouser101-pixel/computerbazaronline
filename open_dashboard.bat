@echo off
title LeadOps Enterprise Dashboard Launcher
echo ========================================================
echo   LeadOps Enterprise CRM & Voice Calling Dashboard
echo ========================================================
echo.
echo Launching your local web dashboard at http://localhost:8000/index.php ...
start "" http://localhost:8000/index.php
"C:\xampp\php\php.exe" -S localhost:8000 -t "%~dp0"
pause
