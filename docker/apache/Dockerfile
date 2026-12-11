# S10 (Semgrep php-version-usage) : version de correctif explicite. 8.4.28 (19/11/2026)
# contient les correctifs critiques d'octobre (8.4.27, « PHP2Shell ») et de novembre.
# Avec le tag flottant 8.4-apache, une image déjà en cache sur un poste pouvait rester
# sur une version vulnérable, docker compose ne retéléchargeant pas un tag présent.
FROM php:8.4.28-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libicu-dev libzip-dev libpq-dev \
    && docker-php-ext-install intl zip pdo_pgsql opcache \
    && a2enmod rewrite setenvif \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# S10 (alerte ZAP 10037) : PHP n'annonce plus sa version (X-Powered-By) et
# Apache ne détaille plus la sienne dans l'en-tête Server ni dans ses pages.
RUN echo 'expose_php = Off' > "$PHP_INI_DIR/conf.d/zz-security.ini" \
    && printf 'ServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-available/zz-security.conf \
    && a2enconf zz-security

COPY docker/apache/vhost.conf /etc/apache2/sites-available/000-default.conf
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
