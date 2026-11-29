# Deploying Musagh (Ubuntu 24.04 VPS, no control panel)

Target: one VPS (e.g. Contabo, 4 vCPU / 8 GB), Ubuntu 24.04 LTS, root access. Everything below is free software:
Nginx, PHP 8.3-FPM, PostgreSQL 17 (+ `btree_gist`), Google Chrome (PDF reports), Composer + PHPMailer,
Let's Encrypt, cron, ufw. **No secret is ever written in Git**: passwords and keys are typed only into
`config/config.local.php` on the server (ignored by Git).

Files in this folder:

| File | Goes to |
|---|---|
| `config.production.example.php` | `musagh-php/config/config.local.php` (then fill in the values on the server) |
| `nginx-musagh.conf` | `/etc/nginx/sites-available/musagh` |
| `php-musagh.ini` | `/etc/php/8.3/fpm/conf.d/99-musagh.ini` and `/etc/php/8.3/cli/conf.d/99-musagh.ini` |
| `cron-musagh` | `/etc/cron.d/musagh` |
| `backup-musagh.sh` | run from cron (daily database + uploads backup) |

Replace `YOUR-DOMAIN` with the real domain everywhere. Commands run as a sudo user over SSH.

## 0. Before you start (on the laptop)

1. Domain DNS: `A` records for `YOUR-DOMAIN` and `www` -> the server's IPv4 address (wait until `ping YOUR-DOMAIN` shows it).
2. Take a fresh backup of the real database and the uploads, and check it (see the project's backup routine):
   `pg_dump -Fc musagh > musagh-YYYYMMDD.dump` and a zip of `musagh-php/storage/uploads`.
   Finish or decide open register shifts and pending approvals first if you want them closed in the copy you move.

## 1. Server basics and security

```sh
sudo apt update && sudo apt -y upgrade
sudo apt -y install ufw fail2ban unattended-upgrades git unzip curl ca-certificates
sudo ufw allow OpenSSH && sudo ufw allow 'Nginx Full' && sudo ufw --force enable   # 22, 80, 443 only
sudo dpkg-reconfigure -plow unattended-upgrades                                    # automatic security updates
```

Log in with an SSH key; once it works, set `PasswordAuthentication no` in `/etc/ssh/sshd_config` and
`sudo systemctl restart ssh`. PostgreSQL stays on localhost (never open port 5432).

## 2. Software

```sh
# Nginx + PHP 8.3 (Ubuntu 24.04's own version) and the extensions Musagh uses
sudo apt -y install nginx php8.3-fpm php8.3-cli php8.3-pgsql php8.3-gd php8.3-mbstring php8.3-zip \
                    php8.3-curl php8.3-xml composer
php -m | grep -E 'pdo_pgsql|gd|mbstring|zip|curl|fileinfo|exif|ctype'    # all must be listed

# PostgreSQL 17 from the official PostgreSQL repository (Ubuntu 24.04 ships 16); btree_gist is included
sudo apt -y install postgresql-common && sudo /usr/share/postgresql-common/pgdg/apt.postgresql.org.sh -y
sudo apt -y install postgresql-17

# Google Chrome for PDF reports (the Ubuntu "chromium" package is a snap and cannot be used by PHP)
curl -fsSLo /tmp/chrome.deb https://dl.google.com/linux/direct/google-chrome-stable_current_amd64.deb
sudo apt -y install /tmp/chrome.deb && google-chrome --version
```

## 3. Code

```sh
sudo mkdir -p /var/www && cd /var/www
sudo git clone https://github.com/reemalsaleh7/Musagh.git musagh   # private repository: use a read-only deploy key or token
cd /var/www/musagh/musagh-php
sudo composer install --no-dev --optimize-autoloader          # PHPMailer -> vendor/ (not in Git)
sudo mkdir -p storage/uploads/items storage/uploads/logos storage/uploads/support storage/uploads/invoices storage/outbox
sudo chown -R www-data:www-data storage
sudo chmod +x deploy/backup-musagh.sh
```

## 4. Database

```sh
sudo -u postgres psql <<'SQL'
CREATE ROLE musagh_app LOGIN PASSWORD 'TYPE-A-LONG-RANDOM-PASSWORD-HERE';
CREATE DATABASE musagh OWNER musagh_app;
ALTER DATABASE musagh SET timezone TO 'Asia/Bahrain';
SQL
```

Then **either** move the real data (normal case):

```sh
# copy musagh-YYYYMMDD.dump and uploads.zip to the server first (scp), then:
pg_restore -h 127.0.0.1 -U musagh_app -d musagh --no-owner --no-privileges musagh-YYYYMMDD.dump
sudo unzip uploads.zip -d storage/      # must give storage/uploads/items, storage/uploads/logos, ...
sudo chown -R www-data:www-data storage
```

**or** start empty: `sudo -u www-data php database/install.php` and `sudo -u www-data php database/create_admin.php`.

`btree_gist` is created by the app's own user (a trusted extension since PostgreSQL 13): no superuser is needed.

## 5. Configuration (secrets only here)

```sh
sudo cp deploy/config.production.example.php config/config.local.php
sudo nano config/config.local.php        # app_url https://YOUR-DOMAIN, database password, SMTP login
sudo chown root:www-data config/config.local.php && sudo chmod 640 config/config.local.php
sudo -u www-data php database/migrate.php   # "The database is up to date." (applies anything still missing)
```

- `app_url` **must** be `https://YOUR-DOMAIN`: emails use it, and the iPad customer display is linked over it
  (`docs/customer-display-integration.md`). Never set `MUSAGH_DEV_TOOLS` or `MUSAGH_LAN_ORIGIN` on the server.
- Email: create a free SMTP relay account (e.g. Brevo), verify the domain there (it gives SPF/DKIM DNS records to add),
  and put its SMTP host, login and key in `mail.smtp`.

## 6. Web server, PHP, HTTPS

```sh
sudo cp deploy/php-musagh.ini /etc/php/8.3/fpm/conf.d/99-musagh.ini
sudo cp deploy/php-musagh.ini /etc/php/8.3/cli/conf.d/99-musagh.ini
sudo systemctl reload php8.3-fpm
sudo sed 's/YOUR-DOMAIN/your.real.domain/g' deploy/nginx-musagh.conf | sudo tee /etc/nginx/sites-available/musagh > /dev/null
sudo ln -s /etc/nginx/sites-available/musagh /etc/nginx/sites-enabled/musagh && sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx
sudo apt -y install certbot python3-certbot-nginx
sudo certbot --nginx -d your.real.domain -d www.your.real.domain --redirect     # free certificate, auto-renewed
```

## 7. Scheduled tasks and backups

```sh
sudo mkdir -p /var/log/musagh && sudo chown www-data:www-data /var/log/musagh
sudo cp deploy/cron-musagh /etc/cron.d/musagh && sudo chmod 644 /etc/cron.d/musagh
sudo -u www-data php scripts/refresh-gold-price.php          # once by hand: "Gold price updated ..." or "not due yet"
sudo deploy/backup-musagh.sh                                  # once by hand: "backup ok ..."
```

Backups stay in `/var/backups/musagh` for 14 days. Download them regularly (e.g. weekly) to another place:
a backup on the same server is lost with the server.

## 8. Checks after deploying (must all pass before using it for real)

| Check | How |
|---|---|
| HTTPS | `https://your.real.domain` opens with a lock; `http://` redirects to `https://` |
| Sign-in and roles | admin, manager and branch accounts each see only their own pages |
| Gold price | Gold Prices page shows a fresh price; `/var/log/musagh/gold-price.log` gets a line every 10 minutes |
| PDF report | Reports > download PDF. If it fails, test Chrome as PHP's user: `sudo -u www-data google-chrome --headless=new --disable-gpu --no-first-run --user-data-dir=/tmp/chrome-test --print-to-pdf=/tmp/chrome-test.pdf about:blank` and report the message (Ubuntu 24.04's AppArmor may block Chrome's sandbox) |
| Emails | "Forgot password" for a real mailbox arrives (check spam the first time) |
| Uploads | upload a ~5 MB logo and a ~3 MB item photo |
| Customer display on iPad | Sales > Link another device: the QR link starts with `https://your.real.domain/customer-display.php#p=`; scan it on the iPad |
| Times | sales and reports show Bahrain time |

## Updating the site later

```sh
sudo /var/www/musagh/musagh-php/deploy/backup-musagh.sh        # always back up first
cd /var/www/musagh && sudo git pull
cd musagh-php && sudo composer install --no-dev --optimize-autoloader
sudo -u www-data php database/migrate.php
sudo systemctl reload php8.3-fpm
```
