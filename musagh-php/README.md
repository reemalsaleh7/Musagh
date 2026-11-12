# Musagh (PHP + PostgreSQL)

The new Musagh application: HTML, CSS, vanilla JavaScript, PHP and PostgreSQL.
The original Lovable (React) version is kept untouched in the repository root and on the
`backup/lovable-react-original` branch until this version replaces it.

## Folder structure

```
musagh-php/
  config/      config.example.php (template) · config.local.php (your secrets, not in Git)
  database/    schema.sql · setup_local_instance.php · install.php · create_admin.php
  scripts/     start-app.cmd · start-database.cmd · stop-database.cmd · database-status.cmd
  src/         PHP code that is not directly reachable from the browser
  public/      Web root: pages (*.php), api/ endpoints, assets/ (css, js, img)
  storage/     Local runtime files, e.g. outbox/ emails (not in Git)
  tests/       Command-line test scripts
```

## The Musagh database instance

Musagh uses its **own** PostgreSQL instance, separate from any other PostgreSQL server on the
computer. It uses the programs of the installed PostgreSQL 17 but has its own data and port.

| Setting      | Value                                                                  |
|--------------|------------------------------------------------------------------------|
| Data folder  | `%LOCALAPPDATA%\Musagh\pgdata` (outside OneDrive)                      |
| Server log   | `%LOCALAPPDATA%\Musagh\postgres.log`                                   |
| Port         | `5433`, listening on localhost only (`127.0.0.1` and `::1`)            |
| Sign-in      | Password (SCRAM-SHA-256) for every connection                          |
| Database     | `musagh`, owned by `musagh_app`                                        |
| App user     | `musagh_app`, password in `config/config.local.php` (ignored by Git)   |
| Superuser    | `musagh_admin`, password in `%LOCALAPPDATA%\Musagh\superuser-password.txt` (only your Windows user can read it) |

The other PostgreSQL server (Windows service `postgresql-x64-17`, port 5432) is not used or changed.

### Start and stop

Double-click the file in `musagh-php\scripts\`, or run it in a terminal:

| Task                                   | Command                                   |
|----------------------------------------|-------------------------------------------|
| Start database **and** the app         | `musagh-php\scripts\start-app.cmd`        |
| Start the database only                | `musagh-php\scripts\start-database.cmd`   |
| Stop the database (keeps all data)     | `musagh-php\scripts\stop-database.cmd`    |
| Is it running?                         | `musagh-php\scripts\database-status.cmd`  |

The instance is **not** a Windows service, so it does not start by itself after a restart.
Run `start-database.cmd` (or `start-app.cmd`) after turning the computer on.

### First-time setup on a new computer

```
copy musagh-php\config\config.example.php musagh-php\config\config.local.php
C:\xampp\php\php.exe musagh-php/database/setup_local_instance.php
C:\xampp\php\php.exe musagh-php/database/install.php
C:\xampp\php\php.exe musagh-php/database/create_admin.php
```

1. `setup_local_instance.php` creates the separate instance, generates strong passwords and
   saves them to the two files above. It never prints them. It is safe to run again.
2. `install.php` creates the tables (it refuses to run if they already exist).
3. `create_admin.php` asks for the platform administrator's email and name, then prints a
   one-time activation link. Open it in the browser and choose the password there.

### Connecting with pgAdmin or psql (optional)

Server `localhost`, port `5433`, database `musagh`, user `musagh_admin` (password from
`superuser-password.txt`) or `musagh_app` (password from `config.local.php`).

## Run the app

```
musagh-php\scripts\start-app.cmd
```

Open http://localhost:8000 · health check: http://localhost:8000/api/health.php

## Tests

With the app running:

```
C:\xampp\php\php.exe musagh-php/tests/auth_test.php
```

The test creates temporary accounts (emails ending in `@musagh-test.invalid`) and deletes them at the end.

## Security rules used everywhere

- Passwords: `password_hash` / `password_verify` (bcrypt); only hashes are stored.
- Every SQL query uses prepared statements with named parameters.
- Every page and API endpoint checks permissions on the server (`src/permissions.php`).
- Every state-changing request needs the session's CSRF token (`X-CSRF-Token` header).
- Session cookie is HttpOnly and SameSite=Lax; the session ID changes at sign-in.
- Multi-step changes run inside a database transaction (all or nothing).
- PHP error details are logged, never shown to visitors.
