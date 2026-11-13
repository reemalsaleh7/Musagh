@echo off
rem Starts the separate Musagh PostgreSQL instance (port 5433, localhost only).
rem The existing PostgreSQL service on port 5432 is not affected.

set "PG_BIN=C:\Program Files\PostgreSQL\17\bin"
set "PG_DATA=%LOCALAPPDATA%\Musagh\pgdata"
set "PG_LOG=%LOCALAPPDATA%\Musagh\postgres.log"

"%PG_BIN%\pg_isready.exe" -q -h 127.0.0.1 -p 5433
if %errorlevel%==0 (
    echo Musagh database is already running on port 5433.
    goto :eof
)

"%PG_BIN%\pg_ctl.exe" -D "%PG_DATA%" -l "%PG_LOG%" -w start
