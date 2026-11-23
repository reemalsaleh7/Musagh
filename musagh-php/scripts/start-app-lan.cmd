@echo off
rem Starts Musagh so that a customer display on ANOTHER device (iPad) on the same Wi-Fi can connect.
rem   - The cashier keeps using http://localhost:8000 on this laptop.
rem   - Other devices on the Wi-Fi can open ONLY the customer display (see dev_router.php). Every other page
rem     (sign-in, sales, manager, admin) answers "available on the cashier's computer only".
rem   - Nothing is opened on the router and no public tunnel is used: the address works inside this Wi-Fi only.
rem Windows Firewall: allow php.exe on PRIVATE networks only (see docs/customer-display-integration.md).
rem Press Ctrl+C here to stop the PHP server.

call "%~dp0start-database.cmd"
echo.
rem Another server already on port 8000 (e.g. start-app.cmd) would keep answering http://localhost:8000
rem without network mode: Windows sends localhost requests to the more specific 127.0.0.1 listener.
powershell -NoProfile -Command "if (Get-NetTCPConnection -LocalPort 8000 -State Listen -ErrorAction SilentlyContinue) { exit 1 }"
if errorlevel 1 (
    echo Port 8000 is already used by another server ^(probably start-app.cmd^).
    echo Close that server window ^(Ctrl+C^), then run this file again.
    pause
    goto :eof
)

set "LAN_IP="
set "LAN_PROFILE="
for /f "usebackq tokens=1,2 delims=|" %%a in (`powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0lan-address.ps1"`) do (
    set "LAN_IP=%%a"
    set "LAN_PROFILE=%%b"
)
if "%LAN_IP%"=="" (
    echo This laptop is not connected to a Wi-Fi or wired network. Connect it, then run this file again.
    pause
    goto :eof
)
if /i not "%LAN_PROFILE%"=="Private" (
    echo WARNING: Windows treats this network as "%LAN_PROFILE%", not "Private".
    echo The iPad cannot connect until the shop Wi-Fi is set to Private:
    echo   Settings ^> Network ^& internet ^> Wi-Fi ^> this network ^> Network profile type: Private network
    echo Use only the shop's own trusted Wi-Fi, never a public or guest network.
    echo.
)

set "MUSAGH_LAN_ORIGIN=http://%LAN_IP%:8000"
set "MUSAGH_DEV_TOOLS="
echo Cashier (this laptop):  http://localhost:8000
echo Customer display link:  created in Sales ^> "Link another device" (QR code), on %MUSAGH_LAN_ORIGIN%
echo.
rem Logo resizing needs the GD image extension: load it for this server if php.ini does not.
set "PHP_GD="
"C:\xampp\php\php.exe" -m | findstr /x /i "gd" >nul || set "PHP_GD=-d extension=gd"
"C:\xampp\php\php.exe" %PHP_GD% -S 0.0.0.0:8000 -t "%~dp0..\public" "%~dp0dev_router.php"
