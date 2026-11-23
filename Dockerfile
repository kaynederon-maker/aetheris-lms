FROM php:8.2-apache

RUN docker-php-ext-install pdo_mysql

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
 && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
 && printf 'ServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-available/zz-hide-version.conf \
 && a2enconf zz-hide-version

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && printf 'expose_php = Off\nupload_max_filesize = 12M\npost_max_size = 13M\n' > "$PHP_INI_DIR/conf.d/aetheris.ini"

COPY . /var/www/html
RUN mkdir -p /var/www/html/storage/uploads && chown -R www-data:www-data /var/www/html/storage
