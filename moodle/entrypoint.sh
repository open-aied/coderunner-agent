#!/usr/bin/env bash
set -euo pipefail

MOODLE_DIR="/var/www/html/moodle"
MOODLE_DATA="/var/www/moodledata"
CONFIG_PHP="${MOODLE_DIR}/config.php"

WWWROOT="${MOODLE_WWWROOT:-http://localhost}"
SSL_PROXY="${MOODLE_SSL_PROXY:-false}"
AGENT_URL="${CODERUNNER_AGENT_URL:-http://host.docker.internal:8001}"
MOODLE_TIMEZONE_VALUE="${MOODLE_TIMEZONE:-Asia/Tokyo}"

configure_php_timezone() {
    cat > /usr/local/etc/php/conf.d/zz-moodle-timezone.ini << INIEOF
date.timezone = ${MOODLE_TIMEZONE_VALUE}
INIEOF
    echo "[moodle] PHP timezone configured: ${MOODLE_TIMEZONE_VALUE}"
}

configure_moodle_timezone() {
    if [ ! -f "${MOODLE_DIR}/admin/cli/cfg.php" ]; then
        return 0
    fi
    php "${MOODLE_DIR}/admin/cli/cfg.php" --name=timezone --set="${MOODLE_TIMEZONE_VALUE}" >/dev/null
    echo "[moodle] Moodle site timezone configured: ${MOODLE_TIMEZONE_VALUE}"
}

configure_session_cookie() {
    # Moodle's session cookie name is 'MoodleSession' + $CFG->sessioncookie.
    # Setting a per-deployment suffix prevents cookie collisions when multiple
    # PHP/Moodle apps share the same hostname (e.g. behind a reverse proxy).
    [ -f "${MOODLE_DIR}/admin/cli/cfg.php" ] || return 0
    local desired="${MOODLE_SESSION_COOKIE_SUFFIX:-${MOODLE_COOKIE_PREFIX:-cra}}"
    [ -z "${desired}" ] && return 0
    local current
    current=$(php "${MOODLE_DIR}/admin/cli/cfg.php" --name=sessioncookie 2>/dev/null || true)
    if [ "${current}" != "${desired}" ]; then
        php "${MOODLE_DIR}/admin/cli/cfg.php" --name=sessioncookie --set="${desired}" >/dev/null 2>&1 || true
        php "${MOODLE_DIR}/admin/cli/purge_caches.php" >/dev/null 2>&1 || true
        local after
        after=$(php "${MOODLE_DIR}/admin/cli/cfg.php" --name=sessioncookie 2>/dev/null || true)
        if [ "${after}" = "${desired}" ]; then
            echo "[moodle] sessioncookie suffix set to '${desired}' (was '${current:-<unset>}'); cookie name is now MoodleSession${desired}"
        else
            echo "[moodle] sessioncookie update attempted, but value remains '${after:-<unset>}' (desired '${desired}')"
        fi
    fi

    # Clean up the legacy/no-op 'cookieprefix' row if a previous deploy wrote one.
    php "${MOODLE_DIR}/admin/cli/cfg.php" --name=cookieprefix --set='' >/dev/null 2>&1 || true
}

# ── Agent API shared secret (docs/lti-1.3-integration.md §6.4 H5) ─────────────
# Moodle is the only caller of the Agent API; it sends this secret in X-CRA-Token.
# Stored in the plugin config on every boot so a changed .env takes effect on restart.
configure_agent_secret() {
    [ -f "${MOODLE_DIR}/admin/cli/cfg.php" ] || return 0
    if [ -z "${AGENT_SHARED_SECRET:-}" ]; then
        echo "[moodle] WARNING AGENT_SHARED_SECRET is not set; the Agent API is not protected by a shared secret."
        return 0
    fi
    local current
    current=$(php "${MOODLE_DIR}/admin/cli/cfg.php" --component=local_coderunner_agent \
        --name=agent_shared_secret 2>/dev/null || true)
    if [ "${current}" != "${AGENT_SHARED_SECRET}" ]; then
        php "${MOODLE_DIR}/admin/cli/cfg.php" --component=local_coderunner_agent \
            --name=agent_shared_secret --set="${AGENT_SHARED_SECRET}" >/dev/null
        echo "[moodle] Agent API shared secret updated"
    fi
}

# ── LTI 1.3 tool (docs/lti-1.3-integration.md §6.1) ───────────────────────────
# LTI_ENABLED=true turns this Moodle into an LTI tool the school's official Moodle can
# launch. Every step is idempotent, and LTI_ENABLED=false changes nothing (an admin may
# have set LTI up by hand). Each course is then registered on lti.php or with
# scripts/lti-course-tool.sh (§6.6, §8.2).
LTI_FRAME_CONF="/etc/apache2/conf-enabled/zz-lti-frame-ancestors.conf"

cfg_get() { php "${MOODLE_DIR}/admin/cli/cfg.php" --name="$1" 2>/dev/null || true; }
cfg_set() { php "${MOODLE_DIR}/admin/cli/cfg.php" --name="$1" --set="$2" >/dev/null; }

# Add an item to a comma-separated setting, keeping what is there. Fails if already present.
cfg_list_add() {
    local current
    current=$(cfg_get "$1")
    if [[ ",${current}," == *",$2,"* ]]; then
        return 1
    fi
    cfg_set "$1" "${current:+${current},}$2"
}

# LTI_PLATFORM_HOSTS → one origin per line (https:// assumed, path dropped).
lti_platform_origins() {
    local entry entries
    IFS=',' read -ra entries <<< "${LTI_PLATFORM_HOSTS:-}"
    for entry in "${entries[@]}"; do
        entry="${entry//[[:space:]]/}"
        [ -n "${entry}" ] || continue
        [[ "${entry}" == *"://"* ]] || entry="https://${entry}"
        echo "${entry}" | sed -E 's|^([A-Za-z][A-Za-z0-9+.-]*://[^/]+).*|\1|'
    done
}

# Moodle's curl blocks private addresses (curlsecurityblockedhosts). Only warn: opening a
# range automatically could expose internal services to SSRF (§7.2).
lti_warn_private_platform() {
    local origin host ip
    while read -r origin; do
        host=$(echo "${origin}" | sed -E 's|^[^:]+://||; s|:[0-9]+$||')
        [ "${host}" = "localhost" ] && continue
        for ip in $(getent ahosts "${host}" 2>/dev/null | awk '{print $1}' | sort -u); do
            if [[ "${ip}" =~ ^(10\.|127\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.|::1$|f[cd]) ]]; then
                echo "[moodle] LTI: ${host} resolves to private address ${ip}; Moodle blocks it by default."
                echo "[moodle]      Remove only ${ip} from Site administration > Security > HTTP security > cURL blocked hosts."
            fi
        done
    done < <(lti_platform_origins)
}

configure_lti() {
    [ -f "${MOODLE_DIR}/admin/cli/cfg.php" ] || return 0
    if [ "${LTI_ENABLED:-false}" != "true" ]; then
        rm -f "${LTI_FRAME_CONF}"
        return 0
    fi

    local changed=false
    cfg_list_add auth lti && changed=true
    cfg_list_add enrol_plugins_enabled lti && changed=true
    # enrol/lti/launch.php only redirects to the course when allowframembedding is on; otherwise
    # it stops on a "follow the link below" page. Turning it on also drops Moodle's
    # X-Frame-Options: sameorigin, so Apache sends the same limit as a CSP header below.
    if [ "$(cfg_get allowframembedding)" != "1" ]; then
        cfg_set allowframembedding 1
        changed=true
    fi
    # auth_lti only sends SameSite=None (needed across sites) when the cookie is Secure.
    if [ "${SSL_PROXY}" = "true" ] || [[ "${WWWROOT}" == https://* ]]; then
        if [ "$(cfg_get cookiesecure)" != "1" ]; then
            cfg_set cookiesecure 1
            changed=true
        fi
    else
        echo "[moodle] LTI: WARNING wwwroot is not HTTPS, so launches from another site will fail (fine for the local test bed only)."
    fi
    if $changed; then
        php "${MOODLE_DIR}/admin/cli/purge_caches.php" >/dev/null 2>&1 || true
    fi
    # Students launch in a new window, so no other site may frame this one (mod_headers is on).
    cat > "${LTI_FRAME_CONF}" << 'CSPEOF'
# Generated by entrypoint.sh (LTI_ENABLED=true): allowframembedding is on, so only this site may frame Moodle.
Header always set Content-Security-Policy "frame-ancestors 'self'"
CSPEOF

    local origins
    origins=$(lti_platform_origins | tr '\n' ' ')
    origins="${origins% }"
    if [ -n "${origins}" ]; then
        lti_warn_private_platform
    else
        echo "[moodle] LTI: WARNING LTI_PLATFORM_HOSTS is empty, so no official Moodle can be registered on lti.php. Set it to the official Moodle."
    fi
    # lti.php only accepts these official Moodle addresses (docs/lti-1.3-integration.md §6.6).
    local stored
    stored=$(php "${MOODLE_DIR}/admin/cli/cfg.php" --component=local_coderunner_agent \
        --name=lti_platform_origins 2>/dev/null || true)
    if [ "${stored}" != "${origins}" ]; then
        php "${MOODLE_DIR}/admin/cli/cfg.php" --component=local_coderunner_agent \
            --name=lti_platform_origins --set="${origins}" >/dev/null
    fi
    echo "[moodle] LTI enabled: auth_lti + enrol_lti on, official Moodle: ${origins:-none}"
}

# ── CodeRunner site profile (docs/console.md) ─────────────────────────────────
# CRA_SITE_PROFILE=coderunner hides the parts of Moodle a CodeRunner site does not use and
# makes the CodeRunner console the start page. Applied only once: what an admin changes or
# undoes afterwards (console or cli/site_profile.php --revert) is kept on later restarts.
configure_site_profile() {
    [ -f "${MOODLE_DIR}/admin/cli/cfg.php" ] || return 0
    case "${CRA_SITE_PROFILE:-}" in
        "") return 0 ;;
        coderunner) ;;
        *) echo "[moodle] WARNING unknown CRA_SITE_PROFILE '${CRA_SITE_PROFILE}' (expected: coderunner); ignored."; return 0 ;;
    esac
    if [ -n "$(php "${MOODLE_DIR}/admin/cli/cfg.php" --component=local_coderunner_agent --name=siteprofile_seeded 2>/dev/null || true)" ]; then
        return 0
    fi
    su -s /bin/sh www-data -c "php '${MOODLE_DIR}/local/coderunner_agent/cli/site_profile.php' --apply" || return 0
    php "${MOODLE_DIR}/admin/cli/cfg.php" --component=local_coderunner_agent --name=siteprofile_seeded --set="$(date +%s)" >/dev/null
}

# ── Language packs (English, Japanese, Simplified Chinese) ────────────────────
# MOODLE_LANGS lists the Moodle language packs to install besides English (default: ja zh_cn;
# "none" skips). Packs already installed are kept; a failed download only logs a warning.
# Once per site: English is the default language and the browser language is not used
# (autolang off), so users see English until they pick a language in the language menu or
# arrive over LTI from a university Moodle in another language. Admin changes are kept.
configure_language_packs() {
    [ -f "${MOODLE_DIR}/local/coderunner_agent/cli/install_langpacks.php" ] || return 0
    if [ -z "$(php "${MOODLE_DIR}/admin/cli/cfg.php" --component=local_coderunner_agent --name=langdefaults_seeded 2>/dev/null || true)" ]; then
        cfg_set lang en
        cfg_set autolang 0
        php "${MOODLE_DIR}/admin/cli/cfg.php" --component=local_coderunner_agent --name=langdefaults_seeded --set="$(date +%s)" >/dev/null
    fi
    local langs="${MOODLE_LANGS:-ja zh_cn}"
    [ "${langs}" = "none" ] && return 0
    # shellcheck disable=SC2086
    su -s /bin/sh www-data -c "php '${MOODLE_DIR}/local/coderunner_agent/cli/install_langpacks.php' ${langs}" \
        || echo "[moodle] WARNING could not install language packs (${langs}); install them on Site administration > Language > Language packs."
}

# ── Inject agent config into config.php (once, before require_once) ───────────
# Only runs if the marker is missing. To re-inject (e.g. after changing env vars),
# remove the "CODERUNNER_AGENT_URL" line from config.php and restart the container.
inject_agent_config() {
    [ -f "${CONFIG_PHP}" ] || return 0

    # Skip if already injected
    if grep -q "CODERUNNER_AGENT_URL" "${CONFIG_PHP}"; then
        echo "[moodle] Agent config already present in config.php — skipping injection"
        return 0
    fi

    local tmpfile
    tmpfile=$(mktemp)
    cp "${CONFIG_PHP}" "${tmpfile}"

    # Find the require_once line number
    local req_line
    req_line=$(grep -n "require_once(__DIR__" "${tmpfile}" | head -1 | cut -d: -f1)
    if [ -z "${req_line}" ]; then
        rm -f "${tmpfile}"
        return 0
    fi

    # Rebuild config.php: everything before require_once → agent block → require_once onwards
    head -n "$((req_line - 1))" "${tmpfile}" > "${CONFIG_PHP}"

    if [ "${SSL_PROXY}" = "true" ]; then
        cat >> "${CONFIG_PHP}" << CFGEOF
// ── CodeRunner Agent production config ───────────────────────────────────────
\$CFG->sslproxy = true;
define('CODERUNNER_AGENT_URL', '${AGENT_URL}');

CFGEOF
    else
        cat >> "${CONFIG_PHP}" << CFGEOF
// ── CodeRunner Agent development config ──────────────────────────────────────
\$CFG->cachejs        = false;
\$CFG->jsrev          = -1;
\$CFG->cachetemplates = false;
define('CODERUNNER_AGENT_URL', '${AGENT_URL}');

CFGEOF
    fi

    tail -n +"${req_line}" "${tmpfile}" >> "${CONFIG_PHP}"
    chown www-data:www-data "${CONFIG_PHP}"
    rm -f "${tmpfile}"
    echo "[moodle] Agent config injected into config.php (sslproxy=${SSL_PROXY})"
}

# ── Wait for MySQL ────────────────────────────────────────────────────────────
echo "[moodle] Waiting for MySQL at ${MOODLE_DB_HOST}..."
until mysql -h "${MOODLE_DB_HOST}" -u"${MOODLE_DB_USER}" \
      -p"${MOODLE_DB_PASS}" "${MOODLE_DB_NAME}" \
      --ssl=0 -e "SELECT 1" \
      >/dev/null 2>&1; do
    sleep 3
done
echo "[moodle] MySQL is ready."

configure_php_timezone

# ── Fix permissions ───────────────────────────────────────────────────────────
chown -R www-data:www-data "${MOODLE_DATA}" 2>/dev/null || true

# ── First-time install ────────────────────────────────────────────────────────
if [ ! -f "${CONFIG_PHP}" ]; then
    echo "[moodle] Running Moodle installer (wwwroot=${WWWROOT})..."
    install_args=(
        --wwwroot="${WWWROOT}"
        --dataroot="${MOODLE_DATA}"
        --dbtype=mysqli
        --dbhost="${MOODLE_DB_HOST}"
        --dbname="${MOODLE_DB_NAME}"
        --dbuser="${MOODLE_DB_USER}"
        --dbpass="${MOODLE_DB_PASS}"
        --adminuser="${MOODLE_ADMIN_USER}"
        --adminpass="${MOODLE_ADMIN_PASS}"
        --adminemail="${MOODLE_ADMIN_EMAIL}"
        --fullname="CodeRunner Agent Course"
        --shortname="CRA"
        --non-interactive
        --agree-license
    )
    if php "${MOODLE_DIR}/admin/cli/install.php" --help 2>&1 | grep -q -- "--timezone"; then
        install_args+=(--timezone="${MOODLE_TIMEZONE_VALUE}")
    fi
    php "${MOODLE_DIR}/admin/cli/install.php" "${install_args[@]}"
    echo "[moodle] Installation complete."
fi

# ── Inject agent config (every boot, before require_once) ─────────────────────
inject_agent_config

# ── Upgrade DB (picks up newly mounted plugins) ───────────────────────────────
echo "[moodle] Running Moodle upgrade (plugin detection)..."
php "${MOODLE_DIR}/admin/cli/upgrade.php" --non-interactive 2>&1 | tail -5 || true

configure_moodle_timezone
configure_session_cookie
configure_agent_secret
configure_lti
configure_language_packs
configure_site_profile

# ── Cron (every minute) + nightly cron-log truncation ───────────────────────
# cron.d uses a minimal PATH (/usr/bin:/bin); PHP from the image lives in /usr/local/bin,
# so a bare `php` often never runs and async work (e.g. course restore) stays "Process pending".
PHP_CLI="/usr/local/bin/php"
CRON_LOG="${MOODLE_DATA}/moodle-cron.log"
touch "${CRON_LOG}" 2>/dev/null || true
chown www-data:www-data "${CRON_LOG}" 2>/dev/null || true
cat > /etc/cron.d/moodle-cron <<CRONEOF
SHELL=/bin/sh
PATH=/usr/local/bin:/usr/bin:/bin
* * * * * www-data ${PHP_CLI} ${MOODLE_DIR}/admin/cli/cron.php --keep-alive=0 >>${CRON_LOG} 2>&1
0 3 * * * root /usr/bin/find ${MOODLE_DATA} -maxdepth 1 -name 'moodle-cron.log' -size +50M -exec /usr/bin/truncate -s 0 {} \;

CRONEOF
chmod 0644 /etc/cron.d/moodle-cron
rm -f /etc/cron.d/moodle-cron.off 2>/dev/null || true
pkill cron 2>/dev/null || true
cron

# ── Configure Apache sub-path alias (if wwwroot has a path) ───────────────────
MOODLE_PATH=$(echo "${WWWROOT}" | sed -n 's|https\?://[^/]*\(/.*\)|\1|p')
if [ -n "${MOODLE_PATH}" ]; then
    cat > /etc/apache2/conf-enabled/moodle-subpath.conf << APACHEEOF
Alias ${MOODLE_PATH} /var/www/html/moodle
<Directory /var/www/html/moodle>
    AllowOverride All
    Require all granted
</Directory>
APACHEEOF
    echo "[moodle] Apache Alias configured: ${MOODLE_PATH} -> /var/www/html/moodle"
fi

echo "[moodle] Starting Apache..."
exec "$@"
