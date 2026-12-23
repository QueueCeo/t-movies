#!/usr/bin/env bash
set -euo pipefail

# Queue Movies Production Backup Script (Zero Hardcoded Secrets)
# Backs up MariaDB (gzip), videos/configuration.php, brand.json, brand/logo.png,
# and poster thumbnails, retaining 14 days locally with an optional rclone offsite sync hook.
#
# Cron example (daily at 03:15 UTC):
#   15 3 * * * APP_DIR=/opt/avideo BACKUP_DIR=/var/backups/queue-movies /opt/avideo/scripts/backup.sh >> /var/log/queue-movies-backup.log 2>&1

APP_DIR="${APP_DIR:-/opt/avideo}"
ENV_FILE="${ENV_FILE:-${APP_DIR}/deploy/.env}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/queue-movies}"
RETENTION_DAYS="${RETENTION_DAYS:-14}"
RCLONE_REMOTE="${RCLONE_REMOTE:-}"
COMPOSE_FILE="${APP_DIR}/deploy/docker-compose.yml"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
DEST="${BACKUP_DIR}/${STAMP}"

if [ ! -f "${ENV_FILE}" ]; then
    echo "[backup] ERROR: ${ENV_FILE} not found." >&2
    exit 1
fi

set -a
# shellcheck source=/dev/null
. "${ENV_FILE}"
set +a

VIDEOS_DIR="${VIDEOS_STORAGE_PATH:-/mnt/storage/videos}"
DB_NAME="${DB_NAME:-avideo}"
DB_USER="${DB_USER:-avideo}"

umask 077
mkdir -p "${DEST}"

echo "[backup] Starting backup ${STAMP} -> ${DEST}"

# 1. Consistent single-transaction MariaDB dump (includes all AVideo + custom_platform_* tables)
docker compose -f "${COMPOSE_FILE}" exec -T \
    -e MYSQL_PWD="${DB_PASS}" \
    mariadb mariadb-dump \
    --single-transaction --quick --routines --triggers \
    -u "${DB_USER}" "${DB_NAME}" | gzip -9 > "${DEST}/mariadb-${DB_NAME}.sql.gz"

# 2. Critical config & brand assets (excluding raw video segments)
CONFIG_FILES=()
[ -f "${VIDEOS_DIR}/configuration.php" ] && CONFIG_FILES+=("${VIDEOS_DIR}/configuration.php")
[ -f "${APP_DIR}/brand.json" ] && CONFIG_FILES+=("${APP_DIR}/brand.json")
[ -f "${APP_DIR}/brand/logo.png" ] && CONFIG_FILES+=("${APP_DIR}/brand/logo.png")
[ -f "${APP_DIR}/deploy/.env" ] && CONFIG_FILES+=("${APP_DIR}/deploy/.env")

if [ "${#CONFIG_FILES[@]}" -gt 0 ]; then
    tar -czf "${DEST}/config-and-brand.tar.gz" "${CONFIG_FILES[@]}"
fi

# 3. Movie & series poster artwork (.jpg / .png / .webp inside videos/)
if [ -d "${VIDEOS_DIR}" ]; then
    (
        cd "${VIDEOS_DIR}"
        find . -maxdepth 2 -type f \( -iname "*.jpg" -o -iname "*.jpeg" -o -iname "*.png" -o -iname "*.webp" \) -print0 \
            | tar --null -T - -czf "${DEST}/posters.tar.gz" 2>/dev/null || true
    )
fi

# 4. Generate SHA-256 checksums
(cd "${DEST}" && sha256sum ./* > SHA256SUMS)

# 5. Optional offsite sync via rclone (set RCLONE_REMOTE=b2:queue-movies-backups/prod)
if [ -n "${RCLONE_REMOTE}" ] && command -v rclone >/dev/null 2>&1; then
    echo "[backup] Syncing ${DEST} to offsite remote ${RCLONE_REMOTE}/${STAMP}"
    rclone copy "${DEST}" "${RCLONE_REMOTE}/${STAMP}" --transfers 4
fi

# 6. Prune local backups older than RETENTION_DAYS
find "${BACKUP_DIR}" -mindepth 1 -maxdepth 1 -type d -mtime "+${RETENTION_DAYS}" -exec rm -rf {} +

echo "[backup] Completed successfully: ${DEST}"
