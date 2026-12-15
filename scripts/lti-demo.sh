#!/usr/bin/env bash
# Demo helper for the LTI 1.3 local test bed. DEVELOPMENT ONLY.
# Run the demo with docs/lti-demo-script.md; this script prepares state and shows results.
#
#   scripts/lti-demo.sh up               start the test bed (same as scripts/lti-dev.sh up)
#   scripts/lti-demo.sh seed             create demo users/resources (same as scripts/lti-dev.sh seed)
#   scripts/lti-demo.sh status           containers and registrations (scripts/lti-dev.sh status)
#   scripts/lti-demo.sh down             stop the test bed (scripts/lti-dev.sh down)
#   scripts/lti-demo.sh check            check that the test bed is ready for a demo
#   scripts/lti-demo.sh reset            return both sides to "before the first launch"
#   scripts/lti-demo.sh accounts         print the demo logins (from .lti-dev/credentials.env)
#   scripts/lti-demo.sh show             show what the tool learned over LTI (accounts, roles, links)
#   scripts/lti-demo.sh rename <名字>    rename the student on the platform and log them out
#   scripts/lti-demo.sh decode [<jwt>]   decode an id_token copied from DevTools (or from stdin)
set -euo pipefail

cd "$(dirname "$0")/.."

GREEN='\033[0;32m'; YELLOW='\033[1;33m'; RED='\033[0;31m'; BOLD='\033[1m'; NC='\033[0m'
info()  { echo -e "${GREEN}[lti-demo]${NC} $*"; }
warn()  { echo -e "${YELLOW}[lti-demo]${NC} $*"; }
error() { echo -e "${RED}[lti-demo]${NC} $*" >&2; exit 1; }

CREDS=".lti-dev/credentials.env"
PLATFORM="http://localhost:${LTI_DEV_PLATFORM_PORT:-8080}"
TOOL="http://localhost"

load_credentials() {
    [ -f "${CREDS}" ] || error "${CREDS} not found; run scripts/lti-demo.sh up && scripts/lti-demo.sh seed first."
    set -a
    # shellcheck disable=SC1090
    . "${CREDS}"
    set +a
}

tool_php()     { docker exec -u www-data cra-moodle php "$@"; }
platform_php() { docker exec -u www-data cra-lti-platform php "$@"; }

cmd_check() {
    local ok=true running
    running=$(docker ps --format '{{.Names}}')
    for c in cra-moodle cra-lti-platform cra-agent cra-db; do
        if grep -qx "$c" <<<"${running}"; then
            echo "  ✓ container $c"
        else
            echo "  ✗ container $c is not running"; ok=false
        fi
    done
    for url in "${TOOL}/login/index.php" "${PLATFORM}/login/index.php"; do
        if curl -sf -o /dev/null "$url"; then echo "  ✓ $url"; else echo "  ✗ $url"; ok=false; fi
    done
    if $ok; then
        local toolstate
        toolstate=$(tool_php /lti-dev/demo_tool.php --action=show 2>/dev/null || true)
        if grep -qF "${PLATFORM}" <<<"${toolstate}"; then
            echo "  ✓ course tool registration found on the tool"
        else
            echo "  ✗ no completed registration on the tool; run scripts/lti-demo.sh seed"; ok=false
        fi
        if [ "$(platform_php -r 'define("CLI_SCRIPT",1); require "/var/www/html/moodle/config.php";
                echo $DB->count_records_sql("SELECT COUNT(1) FROM {lti_types} t JOIN {course} c ON c.id = t.course
                    WHERE c.shortname = ? AND t.state = 1 AND t.clientid IS NOT NULL", ["PROG101"]);')" -ge 1 ]; then
            echo "  ✓ course tool is set up in PROG101 on the platform"
        else
            echo "  ✗ no course tool in PROG101 on the platform; run scripts/lti-demo.sh seed"; ok=false
        fi
    fi
    $ok && info "ready for the demo" || error "not ready; start with: scripts/lti-demo.sh up && scripts/lti-demo.sh seed"
}

cmd_reset() {
    info "resetting the platform (activities, demo users, sessions)..."
    platform_php /lti-dev/demo_platform.php --action=reset
    info "resetting the tool (LTI accounts, bindings, resource links, sessions)..."
    tool_php /lti-dev/demo_tool.php --action=reset --issuer="${PLATFORM}"
    warn "also log out of both sites in the demo browser, or use a fresh private window."
}

cmd_accounts() {
    load_credentials
    echo -e "${BOLD}模拟官方 Moodle  ${PLATFORM}${NC}"
    echo "  管理员    admin       ${LTI_DEV_PLATFORM_ADMIN_PASSWORD}"
    echo "  教师      t.tanaka    ${LTI_DEV_PLATFORM_TEACHER_PASSWORD}"
    echo "  学生      s.suzuki    ${LTI_DEV_PLATFORM_STUDENT_PASSWORD}   （学号 S2026001）"
    echo -e "${BOLD}自建 Moodle（代码评测工具）  ${TOOL}${NC}"
    echo "  本地教师  ltidev_toolteacher  ${LTI_DEV_TOOL_TEACHER_PASSWORD}   （Deep Linking 绑定用）"
}

cmd_show() {
    tool_php /lti-dev/demo_tool.php --action=show --issuer="${PLATFORM}"
    echo
    echo "── 6. Agent 交互记录（按自建 user id 统计） ─────────────────────────"
    docker exec cra-agent python -c '
import sqlite3
rows = sqlite3.connect("/app/data/interactions.db").execute(
    "SELECT user_id, COUNT(*), MAX(timestamp) FROM interactions GROUP BY user_id ORDER BY user_id").fetchall()
print("  （无）" if not rows else "\n".join(f"  user_id={u:<4} 次数={n:<4} 最近={t}" for u, n, t in rows))'
}

cmd_rename() {
    [ -n "${1:-}" ] || error "usage: scripts/lti-demo.sh rename <新名字>"
    platform_php /lti-dev/demo_platform.php --action=rename --firstname="$1"
    warn "the student must log in to the platform again before the next launch carries the new name."
}

cmd_decode() {
    local token="${1:-}"
    if [ -z "$token" ]; then
        echo "Paste the id_token (from DevTools → Network → launch.php → Payload), then press Enter:" >&2
        IFS= read -r token
    fi
    ID_TOKEN="$token" python3 -I - <<'PY'
import base64, json, os, sys

token = os.environ["ID_TOKEN"].strip().strip('"')
parts = token.split(".")
if len(parts) != 3:
    sys.exit("not a JWT (expected header.payload.signature)")

def b64(part):
    return json.loads(base64.urlsafe_b64decode(part + "=" * (-len(part) % 4)))

header, payload = b64(parts[0]), b64(parts[1])
C = "https://purl.imsglobal.org/spec/lti/claim/"
AGS = "https://purl.imsglobal.org/spec/lti-ags/claim/endpoint"
NRPS = "https://purl.imsglobal.org/spec/lti-nrps/claim/namesroleservice"

def get(*path):
    cur = payload
    for key in path:
        if not isinstance(cur, dict) or key not in cur:
            return "（未发送）"
        cur = cur[key]
    return cur

rows = [
    ("签名算法 / 密钥 id", f'{header.get("alg")} / {header.get("kid")}'),
    ("iss（平台）", get("iss")),
    ("平台产品 / 版本号", f'{get(C + "tool_platform", "product_family_code")} / {get(C + "tool_platform", "version")}'),
    ("aud（client_id）", get("aud")),
    ("deployment_id", get(C + "deployment_id")),
    ("消息类型", get(C + "message_type")),
    ("sub（官方用户 id）", get("sub")),
    ("姓名", f'{get("given_name")} {get("family_name")}'),
    ("邮箱", get("email")),
    ("学号 lis.person_sourcedid", get(C + "lis", "person_sourcedid")),
    ("官方用户名 ext.user_username", get(C + "ext", "user_username")),
    ("角色", ", ".join(r.rsplit("#", 1)[-1] for r in get(C + "roles")) if isinstance(get(C + "roles"), list) else get(C + "roles")),
    ("官方课程", f'{get(C + "context", "label")} / {get(C + "context", "title")} (id {get(C + "context", "id")})'),
    ("官方活动 resource_link", f'{get(C + "resource_link", "title")} (id {get(C + "resource_link", "id")})'),
    ("custom 参数", json.dumps(get(C + "custom"), ensure_ascii=False)),
    ("语言 locale", get(C + "launch_presentation", "locale")),
    ("成绩服务 AGS", get(AGS, "lineitem") if isinstance(get(AGS), dict) else get(AGS)),
    ("名单服务 NRPS", get(NRPS, "context_memberships_url") if isinstance(get(NRPS), dict) else get(NRPS)),
    ("有效期 iat → exp", f'{get("iat")} → {get("exp")}（{int(get("exp")) - int(get("iat"))} 秒）'
        if isinstance(get("iat"), int) and isinstance(get("exp"), int) else f'{get("iat")} → {get("exp")}'),
]
width = max(len(k.encode("gbk", "replace")) for k, _ in rows)
print("── id_token 关键声明 " + "─" * 44)
for k, v in rows:
    print(f"  {k}{' ' * (width - len(k.encode('gbk', 'replace')))}  {v}")
print("\n── 完整 payload " + "─" * 48)
print(json.dumps(payload, ensure_ascii=False, indent=2))
PY
}

usage() { awk 'NR > 1 && /^#/ { sub(/^# ?/, ""); print; next } NR > 1 { exit }' "$0"; }

case "${1:-}" in
    up|seed|status|down) exec scripts/lti-dev.sh "$@" ;;
    check)    cmd_check ;;
    reset)    cmd_reset ;;
    accounts) cmd_accounts ;;
    show)     cmd_show ;;
    rename)   shift; cmd_rename "$@" ;;
    decode)   shift; cmd_decode "$@" ;;
    "")       usage; exit 1 ;;
    *)        usage; error "unknown command: $1" ;;
esac
