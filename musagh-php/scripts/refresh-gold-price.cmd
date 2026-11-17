@echo off
rem Fetches a new gold price when the saved one is due (used by the scheduled task, can also be run by hand).
rem Output is appended to %LOCALAPPDATA%\Musagh\gold-price-refresh.log

if not exist "%LOCALAPPDATA%\Musagh" mkdir "%LOCALAPPDATA%\Musagh"
"C:\xampp\php\php.exe" "%~dp0refresh-gold-price.php" >> "%LOCALAPPDATA%\Musagh\gold-price-refresh.log" 2>&1
