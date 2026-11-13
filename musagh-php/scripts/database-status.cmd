@echo off
rem Shows whether the separate Musagh PostgreSQL instance is running.

set "PG_BIN=C:\Program Files\PostgreSQL\17\bin"
set "PG_DATA=%LOCALAPPDATA%\Musagh\pgdata"

"%PG_BIN%\pg_ctl.exe" -D "%PG_DATA%" status
"%PG_BIN%\pg_isready.exe" -h 127.0.0.1 -p 5433
