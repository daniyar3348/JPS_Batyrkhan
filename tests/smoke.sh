#!/usr/bin/env bash
# Checks a running, installed OJS from the outside, the way a visitor would.
# Usage: tests/smoke.sh   (reads OJS_BASE_URL, JOURNAL_PATH, JOURNAL_NAME, MAILPIT_PORT from .env)
set -euo pipefail
cd "$(dirname "$0")/.."

# Same reader as ./ojs: values may contain spaces and brackets.
while IFS= read -r line || [ -n "$line" ]; do
    line=${line%$'\r'}
    case "$line" in '' | '#'*) continue ;; esac
    value=${line#*=}
    if [[ $value =~ ^\"(.*)\"$ || $value =~ ^\'(.*)\'$ ]]; then
        value=${BASH_REMATCH[1]}
    fi
    export "${line%%=*}=$value"
done <.env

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
expect 200 "$journal/issue/archive"
expect 200 "$journal/login" 'name="password"'
expect 200 "$journal/user/register" 'name="email"'
expect 200 "$journal/oai?verb=Identify" "<repositoryName>"

echo "Access control"
expect 302 "$base/index/admin"
expect 302 "$journal/management/settings/context"
status=$(curl -s -o /dev/null -w '%{http_code}' -H "Host: not-our-site.example" "$journal")
if [ "$status" = 400 ]; then ok "a foreign host name is refused (400)"; else bad "a foreign host name got $status"; fi

echo "E-mail"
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

if [ "$failures" -gt 0 ]; then
    echo "$failures check(s) failed."
    exit 1
fi
echo "All checks passed."
