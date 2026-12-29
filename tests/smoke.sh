#!/usr/bin/env bash
# Checks a running, installed OJS from the outside, the way a visitor would.
# Usage: tests/smoke.sh   (reads the site's address from .env and the journal's from journal/settings.json)
set -euo pipefail
cd "$(dirname "$0")/.."
export MSYS_NO_PATHCONV=1

# Same reader as ./ojs: values may contain spaces and brackets. As with Docker Compose, a variable already
# set in the shell wins over .env.
from_shell=$'\n'$(compgen -e)$'\n'
while IFS= read -r line || [ -n "$line" ]; do
    line=${line%$'\r'}
    case "$line" in '' | '#'*) continue ;; esac
    value=${line#*=}
    if [[ $value =~ ^\"(.*)\"$ || $value =~ ^\'(.*)\'$ ]]; then
        value=${BASH_REMATCH[1]}
    fi
    key=${line%%=*}
    case "$from_shell" in *$'\n'"$key"$'\n'*) ;; *) export "$key=$value" ;; esac
done <.env

# A value of journal/settings.json, read by PHP in the OJS container: the host may have no JSON tool.
journal_setting() {
    docker compose exec -T ojs php -r 'echo json_decode(file_get_contents("/var/www/jps/journal/settings.json"), true)["journal"][$argv[1]] ?? "";' "$1"
}
JOURNAL_PATH=$(journal_setting urlPath)
JOURNAL_NAME=$(journal_setting name)
FEE=$(journal_setting publicationFee)

base=${OJS_BASE_URL%/}
journal=$base/$JOURNAL_PATH
mailpit=http://localhost:${MAILPIT_PORT:-8025}
body=$(mktemp)
trap 'rm -f "$body"' EXIT
failures=0

ok() { echo "  ok    $*"; }
bad() {
    echo "  FAIL  $*"
    failures=$((failures + 1))
}

# expect <status> <url> [text the page must contain]
expect() {
    local status
    status=$(curl -s -o "$body" -w '%{http_code}' "$2")
    if [ "$status" != "$1" ]; then
        bad "$2 answered $status, expected $1"
    elif [ -n "${3:-}" ] && ! grep -qF -- "$3" "$body"; then
        bad "$2 does not contain \"$3\""
    else
        ok "$2 $status${3:+, has \"$3\"}"
    fi
}

echo "Public pages"
expect 302 "$base/"
expect 200 "$journal" "<title>"
expect 200 "$journal" "$JOURNAL_NAME"
expect 200 "$journal/about" "$JOURNAL_NAME"
expect 200 "$journal/about" "article processing charge of $FEE"
expect 200 "$journal/about/submissions" "Author Guidelines"
expect 200 "$journal/about/submissions" "Research Articles"
expect 200 "$journal/issue/archive"
expect 200 "$journal/login" 'name="password"'
expect 200 "$journal/user/register" 'name="email"'
expect 200 "$journal/oai?verb=Identify" "<repositoryName>"

echo "For search engines"
expect 200 "$base/index/sitemap" "<sitemapindex"
expect 200 "$journal/sitemap" "<loc>$journal/about</loc>"

echo "Theme"
# The journal's theme is active: its home page, its footer, its styles compiled into the stylesheet.
expect 200 "$journal" 'class="jps_intro"'
expect 200 "$journal" "Article processing charge"
expect 200 "$journal/about" 'class="jps_footer_columns"'
expect 200 "$journal/\$\$\$call\$\$\$/page/page/css?name=stylesheet" ".jps_intro"

echo "Access control"
expect 302 "$base/index/admin"
expect 302 "$journal/management/settings/context"
status=$(curl -s -o /dev/null -w '%{http_code}' -H "Host: not-our-site.example" "$journal")
# OJS answers 400; on the server Caddy already refuses it with 421.
if [ "$status" = 400 ] || [ "$status" = 421 ]; then ok "a foreign host name is refused ($status)"; else bad "a foreign host name got $status"; fi

running=$(docker compose ps --status running --services)

echo "Background work"
for service in scheduler worker; do
    if grep -qx "$service" <<<"$running"; then ok "$service is running"; else bad "$service is not running"; fi
done

if [[ $base == https://* ]]; then
    echo "Server"
    host=${base#https://}
    location=$(curl -s -o /dev/null -w '%{redirect_url}' "http://$host/")
    if [[ $location == https://* ]]; then ok "http:// moves to https://"; else bad "http:// does not move to https:// ($location)"; fi
    if grep -qi '^strict-transport-security:' <<<"$(curl -s -D - -o /dev/null "$journal")"; then
        ok "browsers are told to keep to HTTPS"
    else
        bad "no Strict-Transport-Security header"
    fi
    if curl -s -o /dev/null --max-time 5 "http://127.0.0.1:${HTTP_PORT:-8080}/"; then
        bad "OJS answers directly on port ${HTTP_PORT:-8080}, bypassing HTTPS"
    else
        ok "OJS is reachable only through HTTPS"
    fi
    expect 200 "$base/robots.txt" "Sitemap: $base/index/sitemap"
fi

echo "E-mail"
if ! grep -qx mailpit <<<"$running"; then
    echo "  skip  no Mailpit here: mail goes to the real mail service"
else
    # OJS sends a password reset link to the administrator; Mailpit should receive it.
    cookies=$(mktemp)
    curl -s -c "$cookies" -b "$cookies" -o "$body" "$journal/login/lostPassword"
    token=$(grep -o 'name="csrfToken" value="[^"]*"' "$body" | head -n 1 | sed 's/.*value="\([^"]*\)"/\1/')
    curl -s -c "$cookies" -b "$cookies" -o /dev/null "$journal/login/requestResetPassword" \
        --data-urlencode "csrfToken=$token" --data-urlencode "email=$OJS_ADMIN_EMAIL"
    rm -f "$cookies"
    found=no
    for _ in $(seq 1 15); do
        if grep -q 'Password Reset' <<<"$(curl -s "$mailpit/api/v1/search?query=to:$OJS_ADMIN_EMAIL")"; then
            found=yes
            break
        fi
        sleep 1
    done
    if [ "$found" = yes ]; then ok "password reset e-mail reached Mailpit"; else bad "no password reset e-mail in Mailpit"; fi
fi

if [ "$failures" -gt 0 ]; then
    echo "$failures check(s) failed."
    exit 1
fi
echo "All checks passed."
