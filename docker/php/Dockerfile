FROM php:8.3-fpm-alpine

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# PostgreSQL via PDO, opcache, and GD (PNG/JPEG/WEBP) so uploaded screenshots are re-encoded without EXIF/GPS metadata
RUN apk add --no-cache postgresql-libs libpng libjpeg-turbo libwebp \
    && apk add --no-cache --virtual .build-deps postgresql-dev libpng-dev libjpeg-turbo-dev libwebp-dev $PHPIZE_DEPS \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" gd opcache pgsql pdo_pgsql \
    && apk del .build-deps

COPY docker/php/app.ini /usr/local/etc/php/conf.d/app.ini
COPY docker/php/www-pool.conf /usr/local/etc/php-fpm.d/zz-chatwarden.conf

COPY . .

# uploaded bug-report screenshots live outside public/ so Nginx can never execute or serve them directly
RUN mkdir -p /app/storage/uploads && chown www-data:www-data /app/storage/uploads && chmod 750 /app/storage/uploads
