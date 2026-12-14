FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

FROM php:8.4-cli-alpine

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
COPY . .
COPY --from=vendor /app/vendor ./vendor
RUN composer dump-autoload --optimize --no-dev --no-scripts \
    && mkdir -p storage/db storage/framework/cache storage/framework/views storage/logs \
    && chmod +x docker/entrypoint.sh

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    DB_CONNECTION=sqlite \
    DB_DATABASE=/app/storage/db/database.sqlite \
    QUEUE_CONNECTION=database \
    CACHE_STORE=file \
    SESSION_DRIVER=array \
    PHP_CLI_SERVER_WORKERS=4

EXPOSE 8000
ENTRYPOINT ["docker/entrypoint.sh"]
# Built-in server directly (not `artisan serve`, which drops container env vars).
CMD ["php", "-S", "0.0.0.0:8000", "-t", "public", "public/index.php"]
