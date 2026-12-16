#!/usr/bin/env bash
# Instala Drupal en la base de datos vacía. Es idempotente: si Drupal ya está instalado, no reinstala y solo
# emite un enlace de acceso de un solo uso para el administrador.
#
# Se ejecuta como tarea única de ECS con la definición de tarea del servicio drupal (mismas variables y secretos):
#   aws ecs run-task --cluster <prefijo>-cluster --task-definition <prefijo>-drupal --launch-type FARGATE \
#     --network-configuration '...mismas subredes y grupo de seguridad que el servicio...' \
#     --overrides '{"containerOverrides":[{"name":"drupal","command":["/var/www/html/scripts/instalar-drupal.sh"]}]}'
#
# La contraseña del administrador se genera aquí y no se muestra: se entra con el enlace de un solo uso
# (vence en 24 h) y se cambia la contraseña en /user/<id>/edit.
set -euo pipefail
cd /var/www/html

: "${DB_HOST:?Falta DB_HOST}" "${DB_NAME:?Falta DB_NAME}" "${DB_USER:?Falta DB_USER}" "${DB_PASSWORD:?Falta DB_PASSWORD}"
: "${DRUPAL_HASH_SALT:?Falta DRUPAL_HASH_SALT}"

echo "Extensión pg_trgm (requisito de Drupal 11 en PostgreSQL)..."
PGPASSWORD="$DB_PASSWORD" psql \
  "host=$DB_HOST port=${DB_PORT:-5432} dbname=$DB_NAME user=$DB_USER sslmode=${PGSSLMODE:-require}" \
  -v ON_ERROR_STOP=1 -q -c 'CREATE EXTENSION IF NOT EXISTS pg_trgm;'

if drush status --field=bootstrap 2>/dev/null | grep -q Successful; then
  echo "Drupal ya está instalado: no se reinstala."
else
  echo "Instalando Drupal (perfil standard)..."
  admin_pass="$(php -r 'echo bin2hex(random_bytes(24));')"
  drush site:install standard --yes \
    --site-name="${DRUPAL_SITE_NAME:-Portal Gobierno Nacional}" \
    --site-mail="${DRUPAL_SITE_MAIL:-no-reply@example.com}" \
    --account-name="${DRUPAL_ADMIN_USER:-admin}" \
    --account-mail="${DRUPAL_ADMIN_MAIL:-admin@example.com}" \
    --account-pass="$admin_pass" > /dev/null
  unset admin_pass
  echo "Habilitando módulos del portal headless (jsonapi, s3fs)..."
  drush pm:install --yes jsonapi s3fs
fi

# Ajustes idempotentes (también en instalaciones existentes).
# Sin salida a Internet: fuera los módulos que consultan drupal.org en cada cron o página de administración.
for m in announcements_feed update; do
  if drush pm:list --status=enabled --field=name 2>/dev/null | grep -qx "$m"; then
    echo "Desinstalando $m (consulta drupal.org)..."
    drush pm:uninstall --yes "$m"
  fi
done
# Tipos de contenido Página y Artículo: en Drupal 11.4 el perfil standard ya no los crea; vienen en recipes.
for receta in page_content_type article_content_type; do
  tipo="${receta%%_content_type}"
  if ! drush config:get "node.type.$tipo" type > /dev/null 2>&1; then
    echo "Aplicando la recipe $receta..."
    drush recipe:apply "/var/www/html/web/core/recipes/$receta"
  fi
done

# Menús por JSON:API para Next.js (/jsonapi/menu_items/<menú>).
if ! drush pm:list --status=enabled --field=name 2>/dev/null | grep -qx jsonapi_menu_items; then
  drush pm:install --yes jsonapi_menu_items
fi
# Flujo editorial y API del portal de editores (cuenta de servicio con DRUPAL_WRITE_TOKEN).
if ! drush config:get workflows.workflow.editorial id > /dev/null 2>&1; then
  echo "Aplicando la recipe editorial_workflow..."
  drush recipe:apply /var/www/html/web/core/recipes/editorial_workflow
fi
for m in basic_auth portal_editorial; do
  if ! drush pm:list --status=enabled --field=name 2>/dev/null | grep -qx "$m"; then
    drush pm:install --yes "$m"
  fi
done
drush php:script /var/www/html/scripts/configurar-editorial.php

# Identidad por Drupal (Entra ID + tokens para el portal de editores): solo donde el IaC la activa.
if [ -n "${ENTRA_CLIENT_ID:-}" ]; then
  for m in openid_connect simple_oauth; do
    if ! drush pm:list --status=enabled --field=name 2>/dev/null | grep -qx "$m"; then
      echo "Habilitando $m..."
      drush pm:install --yes "$m"
    fi
  done
  drush php:script /var/www/html/scripts/configurar-identidad.php
fi

echo "s3fs: validando el bucket y refrescando la caché de metadatos..."
drush s3fs:refresh-cache
drush cache:rebuild

drush status --fields=drupal-version,db-driver,db-status,bootstrap

uri="${DRUPAL_LOGIN_URI:-http://${DRUPAL_TRUSTED_HOSTS%%,*}:8081}"
echo "Enlace de acceso de un solo uso para el administrador (vence en 24 h):"
drush user:login --uri="$uri" --no-browser --name="${DRUPAL_ADMIN_USER:-admin}"
