FROM php:8.2-fpm

# Instalar dependencias
RUN apt-get update && apt-get install -y \
    git \
    unzip \
    libzip-dev \
    libonig-dev \
    libpq-dev \
    curl \
    npm \
    && docker-php-ext-install pdo_pgsql mbstring zip

# Instalar Composer
COPY --from=composer:2.6 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY . .

RUN composer install --no-interaction --prefer-dist

EXPOSE 8000 8080

CMD php artisan serve --host=0.0.0.0 --port=8000
CMD php artisan reverb:serve --host=0.0.0.0 --port=8080
