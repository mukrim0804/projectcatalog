# syntax=docker/dockerfile:1

# -----------------------------------------------------------------------------
# Stage 1: Production PHP dependencies with Composer layer caching
# -----------------------------------------------------------------------------
FROM composer:2 AS composer-deps

WORKDIR /app

COPY composer.json composer.lock ./

RUN composer install \
    --no-dev \
    --no-interaction \
    --prefer-dist \
    --optimize-autoloader \
    --no-scripts

# -----------------------------------------------------------------------------
# Stage 2: Production PHP-FPM runtime (non-root appuser, UID 1000)
# -----------------------------------------------------------------------------
FROM php:8.3-fpm-alpine AS app

WORKDIR /var/www/html

# Install runtime libraries and compile required PHP extensions
RUN apk add --no-cache \
        libpq \
        icu-libs \
        oniguruma \
    && apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        postgresql-dev \
        icu-dev \
        oniguruma-dev \
    && docker-php-ext-configure intl \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_mysql \
        pdo_pgsql \
        bcmath \
        opcache \
        intl \
    && (php -m | grep -qi '^mbstring$' || docker-php-ext-install -j"$(nproc)" mbstring) \
    && apk del .build-deps \
    && rm -rf /tmp/pear

# Production OPcache and PHP runtime defaults
RUN { \
        echo "opcache.enable=1"; \
        echo "opcache.enable_cli=0"; \
        echo "opcache.memory_consumption=128"; \
        echo "opcache.interned_strings_buffer=16"; \
        echo "opcache.max_accelerated_files=10000"; \
        echo "opcache.validate_timestamps=0"; \
        echo "opcache.revalidate_freq=0"; \
    } > /usr/local/etc/php/conf.d/opcache.ini \
    && { \
        echo "expose_php=Off"; \
        echo "memory_limit=256M"; \
        echo "upload_max_filesize=16M"; \
        echo "post_max_size=16M"; \
    } > /usr/local/etc/php/conf.d/app.ini

# Create non-root appuser (UID 1000) and comment out root-only FPM user/group directives
RUN addgroup -g 1000 -S appuser \
    && adduser -u 1000 -S -G appuser appuser \
    && sed -i -E 's/^(user|group)\s*=.*/; \0/' /usr/local/etc/php-fpm.d/www.conf

# Copy application source and production vendor dependencies
COPY --chown=appuser:appuser . /var/www/html
COPY --from=composer-deps --chown=appuser:appuser /app/vendor /var/www/html/vendor

# Prepare entrypoint and writable Laravel directories
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/entrypoint.sh \
    && chmod +x /usr/local/bin/entrypoint.sh \
    && rm -f bootstrap/cache/*.php \
    && mkdir -p \
        storage/app/public \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && chown -R appuser:appuser storage bootstrap/cache \
    && chmod -R ug+rwX storage bootstrap/cache

USER appuser

# Discover production packages and verify non-root PHP-FPM configuration at build time
RUN php artisan package:discover --ansi \
    && php-fpm -t

EXPOSE 9000

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["php-fpm"]
