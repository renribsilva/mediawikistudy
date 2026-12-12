FROM mediawiki:1.46.4

RUN set -eux; \
    curl -fSL "https://extdist.wmflabs.org/dist/extensions/UserMerge-REL1_46-2724d20.tar.gz" -o /tmp/UserMerge.tar.gz; \
    tar -xzf /tmp/UserMerge.tar.gz -C /var/www/html/extensions; \
    rm -f /tmp/UserMerge.tar.gz; \
    chown -R www-data:www-data /var/www/html/extensions/UserMerge

COPY security-files.conf /etc/apache2/conf-enabled/security-files.conf

RUN echo "Alias /mediawiki /var/www/html" > /etc/apache2/conf-enabled/mediawiki.conf
