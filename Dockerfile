# Imagen base para API, Reverb y queue worker.
# Se usa CLI (no FPM) porque los tres procesos son de larga duración y
# `artisan serve` es suficiente para el entorno local del compose.
FROM php:8.3-cli-bookworm AS base

# Dependencias de sistema y extensiones PHP.
# - pdo_pgsql/pgsql: PostgreSQL real de la app.
# - pdo_sqlite/sqlite3 y mbstring ya vienen en la imagen base (PHPUnit).
# - pcntl: señales de Reverb en Linux.
# - intl: formato de fechas/textos en español.
RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        unzip \
        curl \
        libzip-dev \
        libpq-dev \
        libicu-dev \
        postgresql-client \
    && docker-php-ext-configure intl \
    && docker-php-ext-install -j"$(nproc)" \
        intl \
        pdo_pgsql \
        pgsql \
        zip \
        pcntl \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Etapa de dependencias: se cachea mientras no cambien composer.json/lock.
# Se instalan también las dependencias de desarrollo para poder correr
# `php artisan test` dentro del contenedor.
FROM base AS vendor
COPY composer.json composer.lock ./
RUN composer install \
        --no-interaction \
        --prefer-dist \
        --no-scripts \
        --no-progress \
        --optimize-autoloader

# Etapa final con el código de la aplicación.
FROM base AS app
COPY . .
COPY --from=vendor /var/www/html/vendor ./vendor

RUN composer dump-autoload --optimize \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod +x docker/php-entrypoint.sh

EXPOSE 8010 8080

ENTRYPOINT ["docker/php-entrypoint.sh"]
# Cada servicio del compose sobreescribe este comando (serve, reverb, queue).
# --no-reload hace que `artisan serve` reenvíe todas las variables de entorno
# al servidor `php -S`; sin él solo pasa APP_ENV y el `.env` del host gana
# (por ejemplo DB_HOST=127.0.0.1 en vez de `db`).
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8010", "--no-reload"]
