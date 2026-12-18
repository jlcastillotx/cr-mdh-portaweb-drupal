<?php

/**
 * @file
 * Consumidores OAuth de Drupal Canvas. Idempotente; los ids llegan por variables de entorno y los secretos desde
 * Secrets Manager:
 *  - CANVAS_EDITOR_CLIENT_ID / CANVAS_EDITOR_CLIENT_SECRET: editor Canvas (Next.js). Inicia sesión con usuario y
 *    contraseña de Drupal (grant password, solo dev) y renueva el token con refresh_token.
 *  - CANVAS_CLI_CLIENT_ID / CANVAS_CLI_CLIENT_SECRET: CLI de Canvas (npx canvas push/pull), grant client_credentials.
 *    Opera como el usuario de servicio canvas.cli (rol canvas_cli) con los scopes canvas_* que admiten
 *    client_credentials. El consumidor canvas_headless (vista previa de borradores) no se toca.
 *
 * Uso: drush php:script scripts/configurar-canvas.php
 */

use Drupal\consumers\Entity\Consumer;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

$cliente = (string) getenv('CANVAS_EDITOR_CLIENT_ID');
$secreto = (string) getenv('CANVAS_EDITOR_CLIENT_SECRET');
$cli_cliente = (string) getenv('CANVAS_CLI_CLIENT_ID');
$cli_secreto = (string) getenv('CANVAS_CLI_CLIENT_SECRET');
if ($cliente === '' || $secreto === '') {
  echo "Canvas: inactivo (faltan CANVAS_EDITOR_CLIENT_ID o CANVAS_EDITOR_CLIENT_SECRET).\n";
  return;
}

$grants = ['password', 'refresh_token'];
$disponibles = array_keys(\Drupal::service('plugin.manager.oauth2_grant.processor')->getDefinitions());
$faltan = array_diff($grants, $disponibles);
if ($faltan) {
  throw new \RuntimeException('Grants no disponibles en simple_oauth: ' . implode(', ', $faltan) . '. Disponibles: ' . implode(', ', $disponibles));
}

$almacen = \Drupal::entityTypeManager()->getStorage('consumer');
$existentes = $almacen->loadByProperties(['client_id' => $cliente]);
$consumidor = $existentes ? reset($existentes) : Consumer::create(['client_id' => $cliente]);
$consumidor->set('label', 'Editor Canvas (Next.js)');
$consumidor->set('secret', $secreto);
$consumidor->set('confidential', TRUE);
$consumidor->set('third_party', FALSE);
$consumidor->set('grant_types', $grants);
// Token de acceso corto (15 min); la sesión dura lo mismo que el token de renovación (8 h).
$consumidor->set('access_token_expiration', 900);
$consumidor->set('refresh_token_expiration', 28800);
$consumidor->save();
echo "Consumidor OAuth '$cliente': grants " . implode(', ', $grants) . ".\n";

// CLI de Canvas: consumidor client_credentials con usuario de servicio.
if ($cli_cliente === '' || $cli_secreto === '' || str_starts_with($cli_secreto, 'VALOR-DE-EJEMPLO')) {
  echo "CLI de Canvas: sin configurar (faltan CANVAS_CLI_CLIENT_ID o CANVAS_CLI_CLIENT_SECRET).\n";
  return;
}
if ($cli_cliente === 'canvas_headless') {
  throw new \RuntimeException('canvas_headless es el consumidor de la vista previa: la CLI usa otro consumidor.');
}

// Scopes de Canvas que admiten client_credentials, y los permisos que exigen.
$scopes = [];
$permisos = [];
foreach (Oauth2Scope::loadMultiple() as $scope) {
  if (!str_starts_with($scope->id(), 'canvas_') || $scope->id() === 'canvas_headless' || !$scope->isGrantTypeEnabled('client_credentials')) {
    continue;
  }
  $scopes[$scope->id()] = $scope->getName();
  $conf = $scope->get('granularity_configuration') ?? [];
  if ($scope->get('granularity_id') === 'permission' && !empty($conf['permission'])) {
    $permisos[] = $conf['permission'];
  }
}
ksort($scopes);
$existentes_permisos = array_keys(\Drupal::service('user.permissions')->getPermissions());
$permisos = array_values(array_intersect(array_unique($permisos), $existentes_permisos));

$rol = Role::load('canvas_cli') ?: Role::create(['id' => 'canvas_cli', 'label' => 'CLI de Canvas (servicio)']);
foreach ($permisos as $permiso) {
  $rol->grantPermission($permiso);
}
$rol->save();

$usuario = user_load_by_name('canvas.cli') ?: User::create([
  'name' => 'canvas.cli',
  // Sin login interactivo: contraseña aleatoria que nadie conoce; el acceso es solo por client_credentials.
  'pass' => \Drupal::service('password_generator')->generate(32),
  'status' => 1,
]);
$usuario->addRole('canvas_cli');
$usuario->activate();
$usuario->save();

$existentes = $almacen->loadByProperties(['client_id' => $cli_cliente]);
$cli = $existentes ? reset($existentes) : Consumer::create(['client_id' => $cli_cliente]);
$cli->set('label', 'CLI de Canvas');
$cli->set('secret', $cli_secreto);
$cli->set('confidential', TRUE);
$cli->set('third_party', FALSE);
$cli->set('grant_types', ['client_credentials']);
$cli->set('user_id', $usuario->id());
$cli->set('scopes', array_keys($scopes));
$cli->set('access_token_expiration', 300);
$cli->save();
echo "Consumidor OAuth '$cli_cliente' (client_credentials, usuario canvas.cli): " . count($scopes) . " scopes.\n";
echo "CANVAS_SCOPE=" . implode(' ', $scopes) . "\n";
