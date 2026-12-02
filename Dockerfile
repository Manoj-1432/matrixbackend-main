FROM php:8.3-cli

RUN apt-get update && apt-get install -y \
    libzip-dev \
    libgd-dev \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    unzip \
    git \
    curl \
    && docker-php-ext-install zip gd pdo pdo_mysql bcmath opcache \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

WORKDIR /app
ARG CACHEBUST=2
COPY . .

RUN composer install --optimize-autoloader --no-dev --no-interaction --no-scripts

EXPOSE 8080

# Each step still lets the server start if it fails, but now says so clearly
# in the deploy log (previously "|| true" hid migrate failures completely).
CMD php artisan config:cache || echo "!!! STARTUP: config:cache FAILED" ; \
    php artisan route:cache || echo "!!! STARTUP: route:cache FAILED" ; \
    php artisan migrate --force || echo "!!! STARTUP: migrate FAILED - database updates NOT applied" ; \
    mkdir -p public/tyre-images && \
    php -S 0.0.0.0:${PORT:-8080} -t public
