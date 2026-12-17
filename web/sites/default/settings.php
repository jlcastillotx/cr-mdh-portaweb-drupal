<?php

/**
 * @file
 * Configuración de Drupal para el Portal (ECS Fargate detrás del ALB interno).
 *
 * Todo llega por variables de entorno que define el IaC (infra/modules/ecs) y Secrets Manager.
 * No hay secretos en el repositorio.
 */

$env = static function (string $name, ?string $default = NULL): ?string {
  $value = getenv($name);
  return ($value === FALSE || $value === '') ? $default : $value;
};

// Base de datos: RDS for PostgreSQL. TLS obligatorio (rds.force_ssl = 1); libpq lo toma de PGSSLMODE.
$databases['default']['default'] = [
  'driver' => 'pgsql',
  'namespace' => 'Drupal\\pgsql\\Driver\\Database\\pgsql',
  'autoload' => 'core/modules/pgsql/src/Driver/Database/pgsql/',
  'host' => $env('DB_HOST', 'localhost'),
  'port' => $env('DB_PORT', '5432'),
  'database' => $env('DB_NAME', 'drupal'),
  'username' => $env('DB_USER', 'drupal'),
  'password' => $env('DB_PASSWORD', ''),
  'prefix' => '',
];

// Secreto de la instalación (Secrets Manager: <prefijo>/drupal-hash-salt).
$settings['hash_salt'] = $env('DRUPAL_HASH_SALT', '');

// Hosts confiables: el ALB interno (Next.js y la instancia de pruebas) y localhost (drush, salud).
$trusted = array_filter(array_map('trim', explode(',', (string) $env('DRUPAL_TRUSTED_HOSTS', ''))));
$settings['trusted_host_patterns'] = array_merge(
  ['^localhost$', '^127\.0\.0\.1$'],
  array_map(static fn(string $host): string => '^' . preg_quote($host) . '$', $trusted)
);

// Configuración exportable en el repositorio (drush config:export / config:import).
$settings['config_sync_directory'] = '../config/sync';

// Contenedores efímeros: temporales en /tmp; los archivos persistentes van a S3 (s3fs).
$settings['file_temp_path'] = '/tmp';
$settings['skip_permissions_hardening'] = TRUE;
$settings['update_free_access'] = FALSE;
$settings['file_scan_ignore_directories'] = ['node_modules', 'bower_components'];
$settings['entity_update_batch_size'] = 50;
$settings['entity_update_backup'] = TRUE;

// Sin salida general a Internet (la red solo permite AWS): las llamadas HTTP salientes fallan rápido en lugar de
// colgar la petición hasta el timeout del ALB (504).
$settings['http_client_config']['timeout'] = 5;
$settings['http_client_config']['connect_timeout'] = 3;

// Cron fuera de las peticiones de usuario: automated_cron desactivado (se ejecuta con drush cron programado).
$config['automated_cron.settings']['interval'] = 0;

// s3fs: public:// y private:// en el bucket de media del IaC (carpetas s3fs-public/ y s3fs-private/).
// Credenciales: rol de la tarea ECS (cadena por defecto del SDK de AWS). Los CSS/JS agregados siguen en
// assets:// (disco local, se regeneran solos). Las URL públicas usan el dominio de la CDN, que sirve
// /s3fs-public/* desde el bucket (CloudFront en dev, Akamai www en qa/prod).
$media_bucket = $env('MEDIA_BUCKET', '');
if ($media_bucket !== '') {
  $settings['s3fs.use_s3_for_public'] = TRUE;
  $settings['s3fs.use_s3_for_private'] = TRUE;
  // El bucket no admite ACL (BucketOwnerEnforced): todo se sube privado y la lectura pública de s3fs-public/
  // la da la CDN (CloudFront con OAC en dev, Akamai Site Shield en qa/prod).
  $settings['s3fs.upload_as_private'] = TRUE;
  // El versionado del bucket es para recuperación, no para Drupal: s3fs no sincroniza versiones
  // (evita pedir s3:ListBucketVersions al rol de la tarea).
  $config['s3fs.settings']['disable_version_sync'] = TRUE;
  $settings['file_private_path'] = '/var/www/private';
  $config['s3fs.settings']['bucket'] = $media_bucket;
  $config['s3fs.settings']['region'] = $env('AWS_REGION', 'us-east-1');
  $config['s3fs.settings']['use_https'] = TRUE;
  $config['s3fs.settings']['public_folder'] = 's3fs-public';
  $config['s3fs.settings']['private_folder'] = 's3fs-private';
  $media_domain = $env('MEDIA_PUBLIC_DOMAIN', '');
  $config['s3fs.settings']['use_cname'] = $media_domain !== '';
  $config['s3fs.settings']['domain'] = $media_domain;
}

// Identidad: inicio de sesión con Entra ID (openid_connect) y tokens para el portal de editores (simple_oauth).
// Solo donde el IaC lo activa (editor_auth.mode = "drupal"; hoy qa). Los secretos llegan de Secrets Manager.
// - EDITOR_URL_PUBLICA: dominio https del portal de editores. El ALB editorial manda a Drupal las rutas de
//   inicio de sesión (/user/*, /openid-connect/*, /oauth/*); el módulo portal_editorial las marca como https.
// - El inicio automático hacia Entra ID solo corre en ese dominio. Por el ALB interno (:8081, HTTP) queda el
//   formulario local de Drupal como acceso de emergencia para administradores.
$editor_url = rtrim((string) $env('EDITOR_URL_PUBLICA', ''), '/');
$editor_host = $editor_url !== '' ? (string) parse_url($editor_url, PHP_URL_HOST) : '';
if ($editor_host !== '') {
  $settings['trusted_host_patterns'][] = '^' . preg_quote($editor_host) . '$';
  $settings['portal_editor_host'] = $editor_host;
}
$entra_client_id = $env('ENTRA_CLIENT_ID');
if ($entra_client_id !== NULL) {
  $config['openid_connect.client.entra']['settings']['client_id'] = $entra_client_id;
  $config['openid_connect.client.entra']['settings']['client_secret'] = $env('ENTRA_CLIENT_SECRET', '');
  // Sin el puerto: el ALB agrega el puerto del listener al Host cuando no es 80 ni 443.
  $host_peticion = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
  $config['openid_connect.settings']['autostart_login'] = $editor_host !== '' && $host_peticion === strtolower($editor_host);
}
// Llaves RSA con las que simple_oauth firma los tokens (iguales en todas las tareas). La librería exige archivos
// con permisos 600: se escriben una vez por contenedor y por usuario del sistema (Apache y drush).
$oauth_keys = ['private' => $env('OAUTH_PRIVATE_KEY', ''), 'public' => $env('OAUTH_PUBLIC_KEY', '')];
if ($oauth_keys['private'] !== '' && $oauth_keys['public'] !== '') {
  $oauth_dir = sys_get_temp_dir() . '/simple_oauth-' . (function_exists('posix_geteuid') ? posix_geteuid() : 'php');
  if (!is_dir($oauth_dir)) {
    mkdir($oauth_dir, 0700, TRUE);
  }
  foreach ($oauth_keys as $tipo => $pem) {
    $archivo = "$oauth_dir/$tipo.key";
    if (!is_file($archivo)) {
      file_put_contents($archivo, $pem, LOCK_EX);
      chmod($archivo, 0600);
    }
    $config['simple_oauth.settings']["{$tipo}_key"] = $archivo;
  }
}
unset($oauth_keys);

// Ajustes locales opcionales (no se versionan).
if (file_exists($app_root . '/' . $site_path . '/settings.local.php')) {
  include $app_root . '/' . $site_path . '/settings.local.php';
}
