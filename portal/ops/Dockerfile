FROM php:8.3-apache-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends libonig-dev libc-client2007e-dev libkrb5-dev && docker-php-ext-configure imap --with-kerberos --with-imap-ssl && docker-php-ext-install pdo_mysql mbstring imap && rm -rf /var/lib/apt/lists/*
COPY restricted.conf /etc/apache2/conf-enabled/slax-stage1.conf
RUN printf "expose_php=Off\ndisplay_errors=Off\nlog_errors=On\nsendmail_path=/bin/false\n" > /usr/local/etc/php/conf.d/staging.ini
COPY entrypoint.sh /usr/local/bin/slax-entrypoint
RUN chmod 755 /usr/local/bin/slax-entrypoint
ENTRYPOINT ["slax-entrypoint"]
CMD ["apache2-foreground"]
