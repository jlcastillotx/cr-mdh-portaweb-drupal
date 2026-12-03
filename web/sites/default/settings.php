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

// s3fs: bucket de media del IaC. Credenciales del rol de la tarea ECS (cadena por defecto del SDK de AWS).
// Carpetas s3fs-public/ y s3fs-private/ (las crea el IaC). Todavía no reemplaza public:// (ver README).
$config['s3fs.settings']['bucket'] = $env('MEDIA_BUCKET', '');
$config['s3fs.settings']['region'] = $env('AWS_REGION', 'us-east-1');
$config['s3fs.settings']['use_https'] = TRUE;
$config['s3fs.settings']['public_folder'] = 's3fs-public';
$config['s3fs.settings']['private_folder'] = 's3fs-private';

// Ajustes locales opcionales (no se versionan).
if (file_exists($app_root . '/' . $site_path . '/settings.local.php')) {
  include $app_root . '/' . $site_path . '/settings.local.php';
}
