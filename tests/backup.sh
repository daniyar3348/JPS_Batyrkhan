#!/usr/bin/env bash
# Backups end to end, on a test copy. A published article must survive:
#   1. a restore drill, from this machine's backups and from the off-site copy;
#   2. the loss of all data, restored from this machine's backups;
#   3. the loss of the whole machine, restored from the off-site copy alone.
# The off-site storage is a stand-in S3 server (Versity S3 Gateway) on this machine. A warning e-mail is
# checked too. Deletes all of the copy's data on the way, so it refuses to run where there is no Mailpit.
# Usage: tests/backup.sh
set -euo pipefail
cd "$(dirname "$0")/.."
export MSYS_NO_PATHCONV=1

if ! grep -qx mailpit <<<"$(docker compose ps --status running --services)"; then
    echo "No Mailpit here, so this may be the live site. This test deletes all data: test copies only." >&2
    exit 1
fi

env_value() { sed -n "s/^$1=//p" .env | tail -n 1; }
base=${OJS_BASE_URL:-$(env_value OJS_BASE_URL)}
base=${base%/}
journal=$(docker compose exec -T ojs php -r 'echo json_decode(file_get_contents("/var/www/jps/journal/settings.json"), true)["journal"]["urlPath"];')
mailpit=http://localhost:${MAILPIT_PORT:-$(env_value MAILPIT_PORT)}

# Backups of this test go to their own folders and storage, never to the copy's usual ones.
local_backups=$(mktemp -d)
s3=jps-test-s3
cleanup() {
    docker rm -f "$s3" >/dev/null 2>&1 || true
    # restic wrote these as root, inside a container.
    docker run --rm --entrypoint sh -v "$local_backups:/b" jps-backup -c 'rm -rf /b/*' >/dev/null 2>&1 || true
    rmdir "$local_backups" 2>/dev/null || true
}
trap cleanup EXIT
docker rm -f "$s3" >/dev/null 2>&1 || true
docker run -d --name "$s3" -p 9000:7070 versity/versitygw:v1.12.0 \
    --access test-access --secret test-secret-key posix /tmp >/dev/null
export BACKUP_DIR=$local_backups
export BACKUP_OFFSITE_REPOSITORY=s3:http://host.docker.internal:9000/jps-test-backups
export BACKUP_OFFSITE_ACCESS_KEY=test-access BACKUP_OFFSITE_SECRET_KEY=test-secret-key BACKUP_OFFSITE_REGION=us-east-1
# Mailpit catches the warning whatever the address.
export ALERT_EMAIL=${ALERT_EMAIL:-alerts@test.example}

failures=0
step() { echo "== $*"; }
ok() { echo "  ok    $*"; }
bad() {
    echo "  FAIL  $*"
    failures=$((failures + 1))
}
# article_is online|gone <what is checked>
article_is() {
    local status
    status=$(curl -s -o /dev/null -w '%{http_code}' "$article")
    case "$1:$status" in
    online:200 | gone:[!2]*) ok "$2" ;;
    *) bad "$2 (the article answered $status)" ;;
    esac
}
check() {
    local what=$1
    shift
    if "$@"; then ok "$what"; else bad "$what"; fi
}

step "An article is published"
out=$(docker compose exec -T -e JPS_KEEP_ARTICLE=1 ojs php <tests/workflow.php) || {
    echo "$out"
    exit 1
}
id=$(sed -n 's/^Kept the published article for the backup tests: submission //p' <<<"$out")
article=$base/$journal/article/view/$id
article_is online "the article is online: $article"

step "Backup, copied off-site"
./ojs backup test
./ojs snapshots

step "Restore drills; the site is not touched"
check "drill from this machine's backups" ./ojs restore-drill
check "drill from the off-site copy" ./ojs restore-drill --offsite
article_is online "the site still shows the article"

step "All data lost: restore from this machine's backups"
./ojs reset --yes >/dev/null
./ojs up >/dev/null
article_is gone "the emptied site has no article"
./ojs restore --yes
article_is online "the article is back"

step "The machine lost: restore from the off-site copy alone"
./ojs reset --yes >/dev/null
# A new machine has no local backups.
export BACKUP_DIR=$local_backups/new-machine
./ojs up >/dev/null
./ojs restore --offsite --yes
article_is online "the article is back"

step "The restored site works"
check "the site's checks pass (tests/smoke.sh)" tests/smoke.sh

step "Warnings by e-mail"
echo "This is a test of the server's warnings." | ./ojs alert "Backup test warning"
found=no
for _ in $(seq 1 15); do
    if grep -q 'Backup test warning' <<<"$(curl -s "$mailpit/api/v1/search?query=subject:%22Backup%20test%20warning%22")"; then
        found=yes
        break
    fi
    sleep 1
done
if [ "$found" = yes ]; then ok "the warning reached Mailpit"; else bad "no warning in Mailpit"; fi

if [ "$failures" -gt 0 ]; then
    echo "$failures check(s) failed."
    exit 1
fi
echo "Backups work."
