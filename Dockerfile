# Imagen de Drupal 11 (headless). El pipeline pasa la imagen base publicada por el pipeline 1
# (PHP 8.3 + Apache + pdo_pgsql, docroot web/, Composer incluido). Debe conservar GET /health -> 200.
ARG BASE_IMAGE
FROM ${BASE_IMAGE}

ENV PATH="/var/www/html/vendor/bin:${PATH}" \
    COMPOSER_ALLOW_SUPERUSER=1 \
    PGSSLMODE=require

WORKDIR /var/www/html

# Dependencias primero (capa reutilizable mientras composer.lock no cambie).
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --optimize-autoloader \
    && composer clear-cache

# Código propio: settings.php, salud, módulos y temas custom, configuración y scripts.
COPY apache/portal-health.conf /etc/apache2/conf-enabled/portal-health.conf
COPY web/ web/
COPY config/ config/
COPY scripts/ scripts/

RUN mkdir -p web/sites/default/files /var/www/private \
    && chown -R www-data:www-data web/sites/default/files /var/www/private config \
    && chmod 0444 web/sites/default/settings.php \
    && chmod 0755 scripts/*.sh

EXPOSE 80
