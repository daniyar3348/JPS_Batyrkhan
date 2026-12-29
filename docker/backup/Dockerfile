# Backup tools: MariaDB's client tools, the same version as the database, and restic.
FROM restic/restic:0.20.0 AS restic

FROM mariadb:11.8.10
COPY --from=restic /usr/bin/restic /usr/local/bin/restic
COPY --chmod=0755 jps-backup /usr/local/bin/jps-backup
# Where the database dump and the manifest are put together with the mounted volumes.
RUN mkdir /backup
ENTRYPOINT ["jps-backup"]
