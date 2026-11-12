@echo off
rem Starts the Musagh database (if needed) and the PHP development server.
rem Open http://localhost:8000 in the browser. Press Ctrl+C here to stop the PHP server.

call "%~dp0start-database.cmd"
echo.
echo Musagh is running at http://localhost:8000
"C:\xampp\php\php.exe" -S localhost:8000 -t "%~dp0..\public"
