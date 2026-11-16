@echo off
rem Creates (or replaces) a Windows scheduled task that refreshes the gold price every 10 minutes
rem for the current Windows user. The database must be running (start-database.cmd) for it to work.
rem Remove it again with uninstall-gold-price-task.cmd.

schtasks /Create /F /SC MINUTE /MO 10 /TN "Musagh gold price refresh" /TR "\"%~dp0refresh-gold-price.cmd\""
if errorlevel 1 (
    echo Could not create the scheduled task.
    exit /b 1
)
echo Scheduled task "Musagh gold price refresh" runs every 10 minutes.
echo Log file: %LOCALAPPDATA%\Musagh\gold-price-refresh.log
