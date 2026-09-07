# Dockerfile — front Symfony/Twig (AssetMapper)
#
# Pas d'étape Node : AssetMapper compile les assets côté PHP.
# Même image de base que le back, pour rester cohérent.

FROM php:8.3-apache

# Dépendances système et extensions PHP.
# Pas de pdo_mysql : ce front n'a pas de base de données, il consomme l'API.
RUN apt-get update && apt-get install -y --no-install-recommends \
    git \
    unzip \
    curl \
    libicu-dev \
    libzip-dev \
    libonig-dev \
    && docker-php-ext-install intl zip opcache mbstring \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-enable opcache

COPY docker/apache-vhost.conf /etc/apache2/sites-available/000-default.conf
RUN a2enmod rewrite headers

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

RUN { \
    echo 'opcache.enable=1'; \
    echo 'opcache.validate_timestamps=0'; \
    echo 'opcache.max_accelerated_files=20000'; \
    echo 'opcache.memory_consumption=256'; \
    echo 'opcache.interned_strings_buffer=16'; \
    echo 'opcache.fast_shutdown=1'; \
    } > /usr/local/etc/php/conf.d/opcache-production.ini

# Dépendances d'abord : cette couche est réutilisée tant que
# composer.lock ne change pas.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY . .

ENV APP_ENV=prod
ENV APP_DEBUG=0

RUN composer dump-autoload --optimize --classmap-authoritative --no-interaction \
    && php bin/console cache:clear --no-interaction \
    && php bin/console asset-map:compile --no-interaction \
    && mkdir -p var/cache var/log \
    && chown -R www-data:www-data var public/assets \
    && chown -R www-data:www-data /var/www/html

USER www-data

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD curl -fsS http://localhost/ || exit 1
