FROM mediawiki:1.46.4

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends git ca-certificates; \
    if ! git clone --depth 1 --branch REL1_46 https://gerrit.wikimedia.org/r/mediawiki/extensions/UserMerge.git /var/www/html/extensions/UserMerge; then \
        git clone --depth 1 https://gerrit.wikimedia.org/r/mediawiki/extensions/UserMerge.git /var/www/html/extensions/UserMerge; \
    fi; \
    chown -R www-data:www-data /var/www/html/extensions/UserMerge; \
    apt-get purge -y --auto-remove git; \
    rm -rf /var/lib/apt/lists/*

COPY security-files.conf /etc/apache2/conf-enabled/security-files.conf

RUN echo "Alias /mediawiki /var/www/html" > /etc/apache2/conf-enabled/mediawiki.conf
