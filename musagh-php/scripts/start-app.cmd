@echo off
rem Starts the Musagh database (if needed) and the PHP development server.
rem Open http://localhost:8000 in the browser. Press Ctrl+C here to stop the PHP server.

call "%~dp0start-database.cmd"
echo.
echo Musagh is running at http://localhost:8000
rem Development tools stay OFF here. For the test harnesses use start-app-dev.cmd instead.
set "MUSAGH_DEV_TOOLS="
rem dev_router.php adds Content-Length to PHP pages (needed for VS Code public port forwarding)
"C:\xampp\php\php.exe" -S localhost:8000 -t "%~dp0..\public" "%~dp0dev_router.php"
