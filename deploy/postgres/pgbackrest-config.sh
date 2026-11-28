#!/bin/sh
# Writes the pgBackRest configuration from environment variables.
#
#   PGBACKREST_REPO_TYPE        s3 (production) or posix (a directory, for tests)
#   PGBACKREST_REPO_PATH        path inside the bucket or directory, default /pgbackrest
#   PGBACKREST_S3_ENDPOINT      e.g. s3.example.kz (without https://)
#   PGBACKREST_S3_BUCKET, PGBACKREST_S3_REGION, PGBACKREST_S3_KEY, PGBACKREST_S3_KEY_SECRET
#   PGBACKREST_S3_URI_STYLE     path (most S3-compatible providers) or host
#   PGBACKREST_CIPHER_PASS      encrypts the backups; without it they cannot be restored: keep a copy off the server
#   PGBACKREST_RETENTION_FULL   full backups kept (weekly fulls: 2 = two weeks), default 2
#   PGDATA                      the cluster's directory
#
# Usage: pgbackrest-config.sh [output file]   (default /etc/pgbackrest/pgbackrest.conf)
set -eu
out="${1:-/etc/pgbackrest/pgbackrest.conf}"
: "${PGBACKREST_CIPHER_PASS:?Set PGBACKREST_CIPHER_PASS: backups are encrypted}"
type="${PGBACKREST_REPO_TYPE:-s3}"
{
  echo "[global]"
  echo "repo1-type=$type"
  echo "repo1-path=${PGBACKREST_REPO_PATH:-/pgbackrest}"
  if [ "$type" = "s3" ]; then
    : "${PGBACKREST_S3_ENDPOINT:?}" "${PGBACKREST_S3_BUCKET:?}" "${PGBACKREST_S3_KEY:?}" "${PGBACKREST_S3_KEY_SECRET:?}"
    echo "repo1-s3-endpoint=$PGBACKREST_S3_ENDPOINT"
    echo "repo1-s3-bucket=$PGBACKREST_S3_BUCKET"
    echo "repo1-s3-region=${PGBACKREST_S3_REGION:-us-east-1}"
    echo "repo1-s3-key=$PGBACKREST_S3_KEY"
    echo "repo1-s3-key-secret=$PGBACKREST_S3_KEY_SECRET"
    echo "repo1-s3-uri-style=${PGBACKREST_S3_URI_STYLE:-path}"
  fi
  echo "repo1-cipher-type=aes-256-cbc"
  echo "repo1-cipher-pass=$PGBACKREST_CIPHER_PASS"
  echo "repo1-retention-full=${PGBACKREST_RETENTION_FULL:-2}"
  echo "compress-type=zst"
  echo "start-fast=y"
  echo "process-max=2"
  echo "log-level-console=info"
  echo "log-level-file=detail"
  echo "log-path=${PGBACKREST_LOG_PATH:-/var/log/pgbackrest}"
  echo "lock-path=${PGBACKREST_LOCK_PATH:-/tmp/pgbackrest}"
  echo "spool-path=${PGBACKREST_SPOOL_PATH:-/var/spool/pgbackrest}"
  echo
  echo "[jps]"
  echo "pg1-path=${PGDATA:?}"
  echo "pg1-port=${PGPORT:-5432}"
  echo "pg1-socket-path=${PGBACKREST_SOCKET_PATH:-/var/run/postgresql}"
  echo "pg1-user=${POSTGRES_USER:-postgres}"
} > "$out"
chmod 600 "$out"
