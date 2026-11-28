@echo off
title LeadOps Enterprise v4 Launcher
echo ========================================================
echo   LeadOps Enterprise CRM ^& AI Voice Operations (v4.0)
echo ========================================================
echo.
set APP_ENV=development
set DB_DRIVER=sqlite
set SQLITE_PATH=%~dp0storage\leadops_v4.sqlite

"C:\xampp\php\php.exe" "%~dp0bin\migrate.php"
"C:\xampp\php\php.exe" "%~dp0bin\seed.php"

echo.
echo Starting background Vozon sync ^& outbound worker ...
start "LeadOps Worker" /MIN "C:\xampp\php\php.exe" "%~dp0bin\worker.php" --daemon
echo Starting local server at http://localhost:8000 (Document Root: public/) ...
start "" http://localhost:8000/
"C:\xampp\php\php.exe" -S localhost:8000 -t "%~dp0public"
pause
