# Demo image: SAYA Nexus with PHP's built-in server. For trying it out locally,
# not for production (see docs/DEPLOYMENT.md for a real install).

FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
RUN npm run build

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress
COPY . .
RUN composer dump-autoload --optimize --no-dev --no-scripts

FROM php:8.4-cli-alpine
RUN docker-php-ext-install pdo_mysql
WORKDIR /app
COPY --from=vendor /app /app
COPY --from=assets /app/public/build /app/public/build
COPY docker/demo/entrypoint.sh /usr/local/bin/nexus-demo
RUN chmod +x /usr/local/bin/nexus-demo \
    && cp .env.example .env \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data storage bootstrap/cache .env
USER www-data
ENV PHP_CLI_SERVER_WORKERS=4
EXPOSE 8000
HEALTHCHECK --interval=3s --timeout=3s --start-period=20s --retries=40 \
    CMD wget -q -O /dev/null http://127.0.0.1:8000/up || exit 1
ENTRYPOINT ["nexus-demo"]
