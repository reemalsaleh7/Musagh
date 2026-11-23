@echo off
rem DEVELOPMENT ONLY: starts Musagh WITH development tools (e.g. /dev-customer-display.php).
rem For normal use run start-app.cmd, which keeps development tools off.
rem Never use this on a shared or production server.
rem
rem   start-app-dev.cmd          -> http://localhost:8000
rem   start-app-dev.cmd 8001     -> http://localhost:8001 (e.g. next to a normal server on 8000)

setlocal
set "PORT=%~1"
if "%PORT%"=="" set "PORT=8000"

call "%~dp0start-database.cmd"
echo.
echo Musagh (DEVELOPMENT TOOLS ON) is running at http://localhost:%PORT%
echo Customer display test harness: http://localhost:%PORT%/dev-customer-display.php
set "MUSAGH_DEV_TOOLS=1"
rem Logo resizing needs the GD image extension: load it for this server if php.ini does not.
set "PHP_GD="
"C:\xampp\php\php.exe" -m | findstr /x /i "gd" >nul || set "PHP_GD=-d extension=gd"
"C:\xampp\php\php.exe" %PHP_GD% -S localhost:%PORT% -t "%~dp0..\public" "%~dp0dev_router.php"
endlocal
