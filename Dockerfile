# ============================================================
# MMC ClinicFlow — Demo image (PHP 8.3 + Apache)
# ============================================================

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader \
    --ignore-platform-req=ext-gd --ignore-platform-req=ext-bcmath

FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
        libicu-dev libcurl4-openssl-dev default-mysql-client \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql zip gd intl bcmath \
    && a2enmod rewrite headers \
    && sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf \
    && echo 'ServerName localhost' >> /etc/apache2/apache2.conf \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html
COPY . /var/www/html/
COPY --from=vendor /app/vendor /var/www/html/vendor

RUN mkdir -p /var/www/html/uploads /var/www/html/cache /var/www/html/logs \
       /var/www/html/backups /var/www/html/exports \
    && chown -R www-data:www-data /var/www/html/uploads /var/www/html/cache \
       /var/www/html/logs /var/www/html/backups /var/www/html/exports \
    && chmod -R 775 /var/www/html/uploads /var/www/html/cache /var/www/html/logs \
       /var/www/html/backups /var/www/html/exports \
    && rm -f /var/www/html/.env.local /var/www/html/.env \
    && cp /var/www/html/.env.example /var/www/html/.env.local.default

COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

ENV DB_HOST=demo-db \
    DB_NAME=becenter_demo \
    DB_USER=becenter \
    DB_PASS= \
    APP_ENV=production \
    AUTO_IMPORT=1

EXPOSE 80
ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["apache2-foreground"]
