@echo off
rem Stops the separate Musagh PostgreSQL instance cleanly ("fast" mode: open sessions are closed,
rem all saved data is kept). The existing PostgreSQL service on port 5432 is not affected.

set "PG_BIN=C:\Program Files\PostgreSQL\17\bin"
set "PG_DATA=%LOCALAPPDATA%\Musagh\pgdata"

"%PG_BIN%\pg_ctl.exe" -D "%PG_DATA%" -m fast -w stop
