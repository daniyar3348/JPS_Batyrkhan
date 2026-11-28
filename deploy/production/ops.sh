#!/bin/sh
# Day-to-day operations on the production server. Run from the directory with compose.yaml and .env.
#
#   ./ops.sh deploy [version]        pull images, migrate, restart (version: latest or sha-abc1234)
#   ./ops.sh status                  containers and their health
#   ./ops.sh logs [service]          follow logs
#   ./ops.sh backup full|diff        database backup to the backup bucket (cron: see docs/OPERATIONS.md)
#   ./ops.sh backup-info             backups and the WAL archive that can be restored
#   ./ops.sh restore-drill           restore the latest state into a throwaway database and check it
#   ./ops.sh restore "2026-12-01 10:30:00+05"   put the database back to that moment (stops the platform)
#   ./ops.sh restore latest          the newest state there is (a new server after the old one was lost)
#   ./ops.sh bootstrap               first start: the journal and its administrator
#   ./ops.sh reset-two-factor --email someone@example.org   (or --all) when nobody can sign in with a code
#   ./ops.sh psql                    a database shell
set -eu
cd "$(dirname "$0")"
compose() { docker compose --env-file .env "$@"; }
env_value() { sed -n "s/^$1=//p" .env | tail -n 1; }

ping_monitor() {
  url="$(env_value BACKUP_PING_URL)"
  if [ -n "$url" ]; then
    curl -fsS -m 10 --retry 3 "$url$1" >/dev/null || echo "Could not reach the monitoring address." >&2
  fi
}

case "${1:-}" in
  deploy)
    if [ -n "${2:-}" ]; then
      sed -i "s/^JPS_VERSION=.*/JPS_VERSION=$2/" .env
    fi
    compose pull
    # migrate runs first (the API and the worker wait for it); then everything restarts on the new images.
    compose up -d --remove-orphans
    docker image prune -f >/dev/null
    compose ps
    ;;
  status)
    compose ps
    ;;
  logs)
    compose logs -f --tail 200 ${2:+"$2"}
    ;;
  backup)
    kind="${2:-diff}"
    case "$kind" in full | diff | incr) ;; *) echo "backup full|diff|incr" >&2; exit 2 ;; esac
    # stanza-create does nothing when the repository is already set up.
    if compose exec -T -u postgres db sh -c "pgbackrest --stanza=jps stanza-create && pgbackrest --stanza=jps --type=$kind backup"; then
      ping_monitor ""
    else
      ping_monitor "/fail"
      exit 1
    fi
    ;;
  backup-info)
    compose exec -T -u postgres db pgbackrest --stanza=jps info
    ;;
  restore-drill)
    # A throwaway container from the same image: restore the latest backup and every archived WAL file
    # into its own directory, start PostgreSQL there without archiving, and look at the data.
    if compose run --rm --no-deps -T --entrypoint sh db -c '
      set -e
      pgbackrest-config.sh
      chown postgres:postgres /etc/pgbackrest/pgbackrest.conf
      mkdir -p /tmp/drill && chown postgres:postgres /tmp/drill && chmod 700 /tmp/drill
      su-exec postgres pgbackrest --stanza=jps --pg1-path=/tmp/drill --type=default --target-action=promote restore
      su-exec postgres pg_ctl -D /tmp/drill -w -t 600 start -o "-c archive_mode=off -c listen_addresses=\"\" -c port=5499"
      su-exec postgres psql -p 5499 -U jps -d jps -c "
        SELECT (SELECT count(*) FROM users) AS users,
               (SELECT count(*) FROM submissions) AS submissions,
               (SELECT count(*) FROM published_articles) AS published,
               (SELECT max(created_at) FROM audit_events) AS last_action"
      su-exec postgres pg_ctl -D /tmp/drill -m fast stop
    '; then
      echo "Restore drill passed: the backup restores and the data reads."
      ping_monitor ""
    else
      echo "Restore drill FAILED." >&2
      ping_monitor "/fail"
      exit 1
    fi
    ;;
  restore)
    target="${2:?Give the moment to go back to, e.g. \"2026-12-01 10:30:00+05\", or latest}"
    if [ "$target" = "latest" ]; then
      recovery="--type=default"
    else
      recovery="--type=time --target='$target' --target-action=promote"
    fi
    printf 'This replaces the database with its state at %s. Everything after it is lost. Type RESTORE: ' "$target"
    read -r answer
    [ "$answer" = "RESTORE" ] || { echo "Cancelled."; exit 1; }
    compose stop caddy site web api worker db
    compose run --rm --no-deps -T --entrypoint sh db -c "
      set -e
      pgbackrest-config.sh
      chown postgres:postgres /etc/pgbackrest/pgbackrest.conf
      mkdir -p \"\$PGDATA\" && chown postgres:postgres \"\$PGDATA\" && chmod 700 \"\$PGDATA\"
      su-exec postgres pgbackrest --stanza=jps --delta $recovery restore
    "
    compose up -d
    echo "Restored. Take a full backup now:  ./ops.sh backup full"
    ;;
  bootstrap)
    shift
    compose run --rm api python -m app.cli bootstrap "$@"
    ;;
  reset-two-factor)
    shift
    compose run --rm api python -m app.cli reset-two-factor "$@"
    ;;
  psql)
    compose exec db psql -U jps -d jps
    ;;
  *)
    sed -n '2,15p' "$0"
    exit 2
    ;;
esac
