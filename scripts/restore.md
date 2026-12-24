# Queue Movies — Backup & Disaster Recovery Runbook

## What `scripts/backup.sh` Backs Up
Each timestamped folder under `/var/backups/queue-movies/<YYYYMMDDTHHMMSSZ>/` contains:
1. `mariadb-avideo.sql.gz` — consistent `--single-transaction` dump of all AVideo + `custom_platform_*` tables (videos, users, Active Subscribers, subscription expiries, webhook idempotency log, encode jobs).
2. `config-and-brand.tar.gz` — `/mnt/storage/videos/configuration.php`, `brand.json`, `brand/logo.png`, and `deploy/.env`.
3. `posters.tar.gz` — all poster/backdrop artwork (`.jpg`, `.png`, `.webp`) from `/mnt/storage/videos/`.
4. `SHA256SUMS` — integrity manifest for every archive.

> **Security Note:** Backups contain `deploy/.env` and `configuration.php`. Restrict backup storage permissions (`chmod 700 /var/backups/queue-movies`) and enable server-side encryption on your offsite `rclone` bucket.

---

## Automated Daily Schedule (Cron)
Install on the production Linux host (`crontab -e`):
```cron
15 3 * * * APP_DIR=/opt/avideo BACKUP_DIR=/var/backups/queue-movies RETENTION_DAYS=14 RCLONE_REMOTE="b2:queue-movies-backups/prod" /opt/avideo/scripts/backup.sh >> /var/log/queue-movies-backup.log 2>&1
```

---

## Step-by-Step Restore Procedure

1. **Verify Backup Integrity:**
   ```bash
   cd /var/backups/queue-movies/<STAMP>
   sha256sum -c SHA256SUMS
   ```

2. **Stop Web & Encoder Containers (keep MariaDB running):**
   ```bash
   cd /opt/avideo
   docker compose -f deploy/docker-compose.yml stop avideo-web avideo-encoder
   ```

3. **Restore Config, Brand & Posters (if lost):**
   ```bash
   tar -xzf /var/backups/queue-movies/<STAMP>/config-and-brand.tar.gz -C /
   tar -xzf /var/backups/queue-movies/<STAMP>/posters.tar.gz -C /mnt/storage/videos
   chown -R 33:33 /mnt/storage/videos/configuration.php
   ```

4. **Restore MariaDB Database:**
   ```bash
   set -a; . /opt/avideo/deploy/.env; set +a
   gunzip -c /var/backups/queue-movies/<STAMP>/mariadb-${DB_NAME:-avideo}.sql.gz \
     | docker compose -f deploy/docker-compose.yml exec -T -e MYSQL_PWD="${DB_PASS}" mariadb \
       mariadb -u "${DB_USER:-avideo}" "${DB_NAME:-avideo}"
   ```

5. **Restart Stack & Verify Health:**
   ```bash
   docker compose -f deploy/docker-compose.yml up -d
   docker compose -f deploy/docker-compose.yml exec -T avideo-web php /var/www/html/scripts/configure_avideo.php
   curl -fsSI "https://${DOMAIN}/"
   ```
