FROM node:22-alpine AS frontend
WORKDIR /build
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
RUN NODE_OPTIONS=--max-old-space-size=1536 npm run build

FROM composer:2 AS composer-bin

FROM php:8.3-fpm-alpine AS backend
RUN apk add --no-cache fcgi libzip \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS libzip-dev \
    && docker-php-ext-install -j2 pdo_mysql pcntl opcache zip \
    && apk del .build-deps
COPY --from=composer-bin /usr/bin/composer /usr/local/bin/composer
WORKDIR /var/www/backend
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist
COPY backend/ ./
RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
    storage/logs storage/app/backups bootstrap/cache \
    && composer dump-autoload --no-dev --optimize --no-interaction \
    && chown -R www-data:www-data storage bootstrap/cache
RUN printf '[www]\nping.path = /fpm-ping\n' > /usr/local/etc/php-fpm.d/zz-control-center.conf
USER www-data
CMD ["php-fpm", "-F"]

FROM nginx:alpine AS web
COPY nginx/nginx.conf /etc/nginx/nginx.conf
COPY nginx/control-center.conf /etc/nginx/conf.d/default.conf
COPY --from=frontend /build/dist/ /usr/share/nginx/html/
USER nginx
