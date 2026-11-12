# Musagh (PHP + PostgreSQL)

The new Musagh application: HTML, CSS, vanilla JavaScript, PHP and PostgreSQL.
The original Lovable (React) version is kept untouched in the repository root and on the
`backup/lovable-react-original` branch until this version replaces it.

## Folder structure

```
musagh-php/
  config/      config.example.php (template) · config.local.php (your secrets, not in Git)
  database/    SQL schema and seed files
  src/         PHP code that is not directly reachable from the browser
  public/      Web root: pages (*.php), api/ endpoints, assets/ (css, js, img)
```

## Run locally (Windows + XAMPP PHP)

```
C:\xampp\php\php.exe -S localhost:8000 -t musagh-php/public
```

Open http://localhost:8000 — health check: http://localhost:8000/api/health.php

## Database setup

1. Copy `config/config.example.php` to `config/config.local.php`.
2. Fill in the PostgreSQL user and password there (never commit this file).
