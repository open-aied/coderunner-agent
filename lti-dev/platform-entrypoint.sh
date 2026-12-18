#!/usr/bin/env bash
# Entrypoint for the LTI dev "platform" Moodle (the simulated official Moodle).
# Development only. Wraps the normal moodle/entrypoint.sh with two extra steps:
#   1. Apache listens on $PLATFORM_PORT instead of 80 (port 80 in this shared
#      network namespace belongs to the tool Moodle).
#   2. The platform's own database is created before the normal entrypoint
#      waits for it.
set -euo pipefail

PORT="${PLATFORM_PORT:-8080}"

if [ -z "${MOODLE_ADMIN_PASS:-}" ]; then
    echo "[lti-platform] MOODLE_ADMIN_PASS is empty. Start this service with scripts/lti-dev.sh up." >&2
    exit 1
fi

# ── 1. Apache port ───────────────────────────────────────────────────────────
sed -i -E "s/^Listen [0-9]+$/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i -E "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-enabled/000-default.conf
echo "[lti-platform] Apache will listen on ${PORT}"

# ── 2. Platform database ─────────────────────────────────────────────────────
echo "[lti-platform] Waiting for MySQL (root) at ${MOODLE_DB_HOST}..."
until mysql -h "${MOODLE_DB_HOST}" -uroot -p"${MYSQL_ROOT_PASSWORD}" --ssl=0 -e "SELECT 1" >/dev/null 2>&1; do
    sleep 3
done
mysql -h "${MOODLE_DB_HOST}" -uroot -p"${MYSQL_ROOT_PASSWORD}" --ssl=0 -e "
    CREATE DATABASE IF NOT EXISTS \`${MOODLE_DB_NAME}\`
        DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    GRANT ALL PRIVILEGES ON \`${MOODLE_DB_NAME}\`.* TO '${MOODLE_DB_USER}'@'%';
    FLUSH PRIVILEGES;"
echo "[lti-platform] Database ${MOODLE_DB_NAME} ready"

# ── 3. Normal Moodle entrypoint (install / upgrade / cron / apache) ──────────
exec /entrypoint.sh "$@"
