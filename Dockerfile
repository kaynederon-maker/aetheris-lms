FROM php:8.2-apache

RUN docker-php-ext-install pdo_mysql

# Apache serves only public/, listens on 8080 so it can run as www-data (no root, no NET_BIND_SERVICE),
# hides its version, refuses TRACE and never lists directories.
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
 && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
 && sed -ri -e 's!Listen 80$!Listen 8080!' /etc/apache2/ports.conf \
 && sed -ri -e 's!<VirtualHost \*:80>!<VirtualHost *:8080>!' /etc/apache2/sites-available/000-default.conf \
 && printf 'ServerTokens Prod\nServerSignature Off\nTraceEnable Off\n<Directory ${APACHE_DOCUMENT_ROOT}>\n    Options -Indexes -FollowSymLinks\n</Directory>\n' \
      > /etc/apache2/conf-available/zz-hardening.conf \
 && a2enconf zz-hardening \
 && chown -R www-data:www-data /var/run/apache2 /var/lock/apache2 /var/log/apache2

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && printf 'expose_php = Off\ndisplay_errors = Off\nupload_max_filesize = 12M\npost_max_size = 13M\nsession.cookie_httponly = 1\nsession.use_strict_mode = 1\n' \
      > "$PHP_INI_DIR/conf.d/aetheris.ini"

# Code belongs to root and is read-only for the web user; only storage/ is writable.
COPY --chown=root:root . /var/www/html
RUN mkdir -p /var/www/html/storage/uploads && chown -R www-data:www-data /var/www/html/storage

USER www-data
EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=5s --retries=3 \
  CMD php -r 'exit(@file_get_contents("http://127.0.0.1:8080/index.php?page=login") === false ? 1 : 0);'
