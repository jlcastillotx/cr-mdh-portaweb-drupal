<?php

/**
 * @file
 * Inicio de sesión con Entra ID en Drupal y tokens para el portal de editores. Idempotente.
 *
 *   drush php:script scripts/configurar-identidad.php
 *
 * Solo corre donde el IaC activa la identidad por Drupal (editor_auth.mode = "drupal"; hoy qa). Sin
 * ENTRA_CLIENT_ID no hace nada.
 *
 * - Cliente "entra" de openid_connect (genérico, endpoints del tenant, id_token verificado). El client secret no
 *   se guarda en la base: settings.php lo toma de ENTRA_CLIENT_SECRET.
 * - Rol editor_portal: lo asigna openid_connect a quien traiga en el token alguno de los grupos o roles de
 *   aplicación de ENTRA_GRUPOS_EDITORES (separados por coma). Se quita si deja de traerlo. El valor
 *   "entra:autenticado" lo llevan todos los que entran con Entra ID (ver portal_editorial.module).
 * - Alcance OAuth "editorial" (otorga el rol editor_portal) y cliente OAuth del portal de editores (código de
 *   autorización con PKCE y secreto, sin pantalla de consentimiento).
 */

use Drupal\consumers\Entity\Consumer;
use Drupal\openid_connect\Entity\OpenIDConnectClientEntity;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\user\Entity\Role;

$issuer = rtrim((string) getenv('ENTRA_ISSUER'), '/');
$entra_cliente = (string) getenv('ENTRA_CLIENT_ID');
$editor_url = rtrim((string) getenv('EDITOR_URL_PUBLICA'), '/');
$oauth_cliente = (string) (getenv('EDITOR_OAUTH_CLIENT_ID') ?: 'portal-editores');
$oauth_secreto = (string) getenv('EDITOR_OAUTH_CLIENT_SECRET');
$grupos = array_values(array_filter(array_map('trim', explode(',', (string) (getenv('ENTRA_GRUPOS_EDITORES') ?: 'Portal.Editor')))));

if ($entra_cliente === '') {
  echo "Identidad por Drupal: inactiva (sin ENTRA_CLIENT_ID).\n";
  return;
}
foreach (['ENTRA_ISSUER' => $issuer, 'EDITOR_URL_PUBLICA' => $editor_url, 'EDITOR_OAUTH_CLIENT_SECRET' => $oauth_secreto] as $nombre => $valor) {
  if ($valor === '') {
    throw new \RuntimeException("Falta $nombre para configurar la identidad por Drupal.");
  }
}
if (!str_starts_with($editor_url, 'https://')) {
  throw new \RuntimeException('EDITOR_URL_PUBLICA debe ser https (Entra ID solo devuelve a direcciones https).');
}

// Endpoints del tenant: el issuer es https://login.microsoftonline.com/<tenant>/v2.0.
$tenant = preg_replace('#/v2\.0$#', '', $issuer);

$ajustes = [
  // client_id y client_secret llegan por settings.php (variables de entorno); aquí quedan vacíos.
  'client_id' => '',
  'client_secret' => '',
  'provider_slug' => '',
  'iss_allowed_domains' => '',
  'prompt' => ['select_account'],
  'verify_id_token' => 'strict',
  'issuer' => $issuer,
  'jwks_uri' => "$tenant/discovery/v2.0/keys",
  'id_token_signing_algorithms' => ['RS256'],
  'issuer_url' => $issuer,
  'authorization_endpoint' => "$tenant/oauth2/v2.0/authorize",
  'token_endpoint' => "$tenant/oauth2/v2.0/token",
  // Sin userinfo: los datos salen del id_token verificado, que trae los grupos o roles de aplicación (el
  // userinfo de Microsoft Graph no los incluye).
  'userinfo_endpoint' => '',
  'end_session_endpoint' => "$tenant/oauth2/v2.0/logout",
  'scopes' => ['openid', 'email', 'profile'],
];
$cliente = OpenIDConnectClientEntity::load('entra') ?: OpenIDConnectClientEntity::create([
  'id' => 'entra',
  'label' => 'Entra ID',
  'plugin' => 'generic',
]);
$cliente->set('settings', $ajustes);
$cliente->setStatus(TRUE);
$cliente->save();
echo "Cliente openid_connect 'entra': $issuer (retorno: $editor_url/openid-connect/entra).\n";

// Rol de los editores (los permisos de la API y del flujo editorial; sin acceso a la administración de Drupal).
$rol = Role::load('editor_portal') ?: Role::create(['id' => 'editor_portal', 'label' => 'Editor del portal']);
$permisos = [
  'access content', 'use portal editorial api', 'view any unpublished content', 'view latest version',
  'view all revisions', 'edit any page content', 'edit any article content', 'create page content',
  'create article content',
];
$flujo = \Drupal::entityTypeManager()->getStorage('workflow')->load('editorial');
if ($flujo) {
  foreach (array_keys($flujo->getTypePlugin()->getTransitions()) as $transicion) {
    $permisos[] = "use editorial transition $transicion";
  }
}
foreach ($permisos as $permiso) {
  $rol->grantPermission($permiso);
}
$rol->save();

// Comportamiento de openid_connect. El inicio automático hacia Entra ID lo decide settings.php por dominio.
\Drupal::configFactory()->getEditable('openid_connect.settings')
  ->set('always_save_userinfo', TRUE)
  ->set('connect_existing_users', TRUE)
  ->set('override_registration_settings', TRUE)
  ->set('end_session_enabled', FALSE)
  ->set('user_login_display', 'above')
  ->set('role_mappings', ['editor_portal' => $grupos])
  ->set('force_reset_role_mappings', TRUE)
  ->set('autostart_login', FALSE)
  ->save();
echo 'Rol editor_portal para: ' . implode(', ', $grupos) . ".\n";

// Alcance OAuth "editorial": el token solo lleva el rol editor_portal, y solo si el usuario lo tiene.
// simple_oauth arma el id a partir del nombre: create() exige "name".
$alcance = Oauth2Scope::load('editorial') ?: Oauth2Scope::create(['name' => 'editorial']);
$alcance->set('description', 'Portal de editores: API editorial con los permisos del editor');
$alcance->set('grant_types', [
  'authorization_code' => ['status' => TRUE, 'description' => 'Ingreso al portal de editores'],
  'refresh_token' => ['status' => TRUE, 'description' => 'Renovación de la sesión del portal de editores'],
]);
$alcance->set('umbrella', FALSE);
$alcance->set('parent', NULL);
$alcance->set('granularity_id', 'role');
$alcance->set('granularity_configuration', ['role' => 'editor_portal']);
$alcance->save();

// Cliente OAuth del portal de editores (consumers).
$almacen = \Drupal::entityTypeManager()->getStorage('consumer');
$existentes = $almacen->loadByProperties(['client_id' => $oauth_cliente]);
$consumidor = $existentes ? reset($existentes) : Consumer::create(['client_id' => $oauth_cliente]);
$consumidor->set('label', 'Portal de editores');
$consumidor->set('secret', $oauth_secreto);
$consumidor->set('confidential', TRUE);
$consumidor->set('grant_types', ['authorization_code', 'refresh_token']);
$consumidor->set('redirect', ["$editor_url/auth/callback"]);
$consumidor->set('scopes', ['editorial']);
$consumidor->set('pkce', TRUE);
$consumidor->set('automatic_authorization', TRUE);
$consumidor->set('remember_approval', FALSE);
// Token de acceso corto (15 min); la sesión del portal dura lo mismo que el token de renovación (8 h).
$consumidor->set('access_token_expiration', 900);
$consumidor->set('refresh_token_expiration', 28800);
$consumidor->save();
echo "Cliente OAuth '$oauth_cliente': retorno $editor_url/auth/callback.\n";
