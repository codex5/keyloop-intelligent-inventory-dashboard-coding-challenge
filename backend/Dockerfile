# Laravel API: PHP-FPM + nginx in one container (serversideup/php, includes pdo_pgsql).
ARG PHP_IMAGE=serversideup/php:8.3-fpm-nginx
FROM ${PHP_IMAGE}

ENV NGINX_LISTEN_IP_PROTOCOL=ipv4 \
    PHP_OPCACHE_ENABLE=1 \
    LOG_CHANNEL=stderr \
    LOG_STDERR_FORMATTER=Monolog\\Formatter\\JsonFormatter

WORKDIR /var/www/html

# Dependencies first so code changes don't invalidate this layer.
COPY --chown=www-data:www-data composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist

COPY --chown=www-data:www-data . .
RUN composer dump-autoload --optimize --no-dev \
 && php artisan package:discover --ansi

# Runs on container start (serversideup's entrypoint.d hook): migrate, seed if empty, cache config.
COPY --chmod=755 docker/60-smart-inventory.sh /etc/entrypoint.d/60-smart-inventory.sh
