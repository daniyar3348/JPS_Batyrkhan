# PostgreSQL with pgBackRest: WAL is archived continuously and backups go to an encrypted S3 repository,
# so the database can be restored to any moment of the last two weeks (see docs/OPERATIONS.md).
FROM postgres:17-alpine
RUN apk add --no-cache pgbackrest \
    && mkdir -p /var/log/pgbackrest /var/lib/pgbackrest /var/spool/pgbackrest /etc/pgbackrest \
    && chown -R postgres:postgres /var/log/pgbackrest /var/lib/pgbackrest /var/spool/pgbackrest /etc/pgbackrest
COPY pgbackrest-config.sh /usr/local/bin/pgbackrest-config.sh
COPY entrypoint.sh /usr/local/bin/jps-entrypoint.sh
RUN chmod +x /usr/local/bin/pgbackrest-config.sh /usr/local/bin/jps-entrypoint.sh
ENTRYPOINT ["jps-entrypoint.sh"]
CMD ["postgres"]
