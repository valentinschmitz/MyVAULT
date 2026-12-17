FROM php:8.4-cli-alpine AS vendor
RUN apk add --no-cache libzip \
 && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS libzip-dev \
 && docker-php-ext-install -j$(nproc) pdo_mysql zip \
 && apk del .build-deps
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
COPY composer.json composer.lock symfony.lock* ./
RUN composer install --no-dev --no-scripts --no-progress --prefer-dist --classmap-authoritative
COPY . .
COPY .env.example .env
RUN composer dump-autoload --no-dev --classmap-authoritative

FROM php:8.4-fpm-alpine
RUN apk add --no-cache libzip \
 && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS libzip-dev \
 && docker-php-ext-install -j$(nproc) pdo_mysql opcache zip \
 && apk del .build-deps
WORKDIR /var/www/myvault
COPY --from=vendor --chown=www-data:www-data /app /var/www/myvault
RUN mkdir -p var/cache var/log /var/lib/myvault/uploads \
 && chown -R www-data:www-data var /var/lib/myvault \
 && chmod 750 /var/lib/myvault /var/lib/myvault/uploads
COPY docker/php.ini /usr/local/etc/php/conf.d/myvault.ini
COPY docker/entrypoint.sh /usr/local/bin/myvault-entrypoint
RUN chmod 755 /usr/local/bin/myvault-entrypoint
USER www-data
EXPOSE 9000
ENTRYPOINT ["myvault-entrypoint"]
CMD ["php-fpm"]
