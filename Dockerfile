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
    && composer clear-cache \
    && rm -f web/core/yarn.lock web/core/package.json \
    && rm -rf web/core/modules/package_manager/tests/fixtures \
    && find web vendor -path '*/tests/*' \( -name composer.lock -o -name installed.json -o -name yarn.lock -o -name package-lock.json \) -delete \
    && find vendor -type d -name .scenarios.lock -prune -exec rm -rf {} +
# Fuera de la imagen los manifiestos que no se ejecutan: el yarn.lock de las herramientas de compilación de core y los
# composer.lock de pruebas (uno simula un sitio con "drupal/core 9.8.0"). Inspector los leía como paquetes instalados.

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
