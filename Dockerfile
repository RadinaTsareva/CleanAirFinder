FROM php:8.4-apache-bookworm AS php-base

RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        libcurl4-openssl-dev \
        libpq-dev \
        libzip-dev \
        unzip \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        curl \
        pcntl \
        pdo_pgsql \
        zip \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && for module_file in /etc/apache2/mods-enabled/mpm_*.load; do \
        [ -e "$module_file" ] || continue; \
        module="${module_file##*/}"; \
        module="${module%.load}"; \
        [ "$module" = "mpm_prefork" ] || a2dismod "$module"; \
    done \
    && a2enmod mpm_prefork rewrite headers \
    && apache2ctl -M | awk '$1 ~ /^mpm_.*_module$/ { count++; if ($1 != "mpm_prefork_module") exit 1 } END { if (count != 1) exit 1 }' \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

COPY docker/ports.conf /etc/apache2/ports.conf
COPY docker/000-default.conf /etc/apache2/sites-available/000-default.conf
COPY docker/railway-entrypoint.sh /usr/local/bin/railway-entrypoint
RUN chmod +x /usr/local/bin/railway-entrypoint

FROM php-base AS dependencies

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-interaction --prefer-dist --no-progress --no-scripts

COPY . .
RUN composer dump-autoload --optimize

FROM node:22-bookworm-slim AS assets

WORKDIR /var/www/html
COPY --from=dependencies /var/www/html /var/www/html
RUN npm ci --no-audit --no-fund \
    && npm run build \
    && rm -rf node_modules

FROM php-base AS app

WORKDIR /var/www/html
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY --from=assets /var/www/html /var/www/html
RUN chown -R www-data:www-data storage bootstrap/cache

EXPOSE 8000

ENTRYPOINT ["/usr/local/bin/railway-entrypoint"]
CMD ["apache2-foreground"]
