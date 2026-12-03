#!/usr/bin/env bash
# Crea (o reutiliza) un usuario con el rol administrator y emite su enlace de acceso de un solo uso.
# No define contraseña: el usuario entra con el enlace (vence en 24 h) y la fija en "Mi cuenta → Editar".
#
# Uso (tarea única de ECS con la definición de tarea de drupal):
#   command: ["/var/www/html/scripts/crear-admin.sh", "<usuario>", "<correo>"]
set -euo pipefail
cd /var/www/html

usuario="${1:?Uso: crear-admin.sh <usuario> <correo>}"
correo="${2:?Uso: crear-admin.sh <usuario> <correo>}"

if drush user:information "$usuario" --field=uid > /dev/null 2>&1; then
  echo "El usuario $usuario ya existe: se reutiliza."
else
  drush user:create "$usuario" --mail="$correo"
fi
drush user:unblock "$usuario"
drush user:role:add administrator "$usuario"

uri="${DRUPAL_LOGIN_URI:-http://${DRUPAL_TRUSTED_HOSTS%%,*}:8081}"
echo "Enlace de acceso de un solo uso para $usuario (vence en 24 h):"
drush user:login --uri="$uri" --no-browser --name="$usuario"
