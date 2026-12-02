# Imagen de Drupal. El pipeline 2 pasa la imagen base publicada por el pipeline 1 (PHP 8.3 + Apache, docroot web/).
# Placeholder: responde /health y un diagnóstico de conectividad. Se reemplaza por el proyecto Drupal real
# (drupal/recommended-project con composer install), que debe conservar GET /health -> 200.
ARG BASE_IMAGE
FROM ${BASE_IMAGE}

COPY apache/portal-health.conf /etc/apache2/conf-enabled/portal-health.conf
COPY --chown=www-data:www-data web/ /var/www/html/web/

EXPOSE 80
