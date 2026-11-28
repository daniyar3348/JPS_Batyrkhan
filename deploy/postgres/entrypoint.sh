#!/bin/sh
# Writes the backup configuration (it holds secrets, so it is created at start, never baked into the image),
# then hands over to the official PostgreSQL entrypoint.
set -eu
if [ -n "${PGBACKREST_CIPHER_PASS:-}" ]; then
  /usr/local/bin/pgbackrest-config.sh /etc/pgbackrest/pgbackrest.conf
  chown postgres:postgres /etc/pgbackrest/pgbackrest.conf
else
  echo "WARNING: PGBACKREST_CIPHER_PASS is not set: WAL is not archived and there are no backups." >&2
fi
exec docker-entrypoint.sh "$@"
