# The journal's OJS image: PKP's official image plus our scripts and plugins (the theme and card payments).
ARG OJS_VERSION=3_5_0-7
FROM pkpofficial/ojs:${OJS_VERSION}

USER root

COPY --chmod=0755 bin/ /usr/local/bin/
COPY lib/ /usr/local/lib/jps/
# Added to OJS's own plugins; owned by root, so the web server can read them but not change them.
COPY plugins/ /var/www/html/plugins/
# Behind the HTTPS proxy on the server: the visitor's address and HTTPS reach OJS.
COPY apache/jps-proxy.conf /etc/apache2/conf-available/jps-proxy.conf
RUN a2enmod -q remoteip && a2enconf -q jps-proxy

# config.inc.php lives on its own volume, so the installer's changes survive a rebuilt or updated image.
# OJS always reads it from its own directory, hence the link.
RUN mkdir -p /var/www/config \
    && chown www-data:www-data /var/www/config \
    && rm -f /var/www/html/config.inc.php \
    && ln -s /var/www/config/config.inc.php /var/www/html/config.inc.php \
    && chown -h www-data:www-data /var/www/html/config.inc.php

USER www-data

# PKP's start scripts edit the file this points to; it must be the real file, not the link.
ENV PKP_CONF=/var/www/config/config.inc.php \
    PKP_CMD=/usr/local/bin/jps-start

# Healthy when OJS answers at its own address without an error, which needs PHP and the database.
HEALTHCHECK --interval=10s --timeout=10s --start-period=30s --retries=6 \
    CMD curl -fsS -o /dev/null --max-time 8 -H "Host: $(jps-host)" http://127.0.0.1/ || exit 1
