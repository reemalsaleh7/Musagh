#!/bin/sh
# Musagh - daily backup on the server: the database (pg_dump custom format) and storage/uploads.
# Run by /etc/cron.d/musagh as root. Keeps the last 14 days in /var/backups/musagh.
# A backup on the same server is lost with the server: download these files regularly to another place.
set -eu

APP=/var/www/musagh/musagh-php
DEST=/var/backups/musagh
STAMP=$(date +%Y%m%d-%H%M%S)

mkdir -p "$DEST"
chmod 700 "$DEST"

# Database: as the postgres system user (no password stored anywhere)
runuser -u postgres -- pg_dump -Fc musagh > "$DEST/musagh-$STAMP.dump"
pg_restore --list "$DEST/musagh-$STAMP.dump" > /dev/null   # the file can be read back (no database connection needed)

# Uploaded files (item photos, logos, stamps, support screenshots, invoice copies)
tar -czf "$DEST/uploads-$STAMP.tar.gz" -C "$APP/storage" uploads

find "$DEST" -type f \( -name 'musagh-*.dump' -o -name 'uploads-*.tar.gz' \) -mtime +14 -delete
echo "$(date '+%F %T') backup ok: musagh-$STAMP.dump, uploads-$STAMP.tar.gz"
