<?php

/**
 * @file
 * Consumidor OAuth del editor Canvas (Next.js) en Drupal. Idempotente: crea o actualiza el consumidor con el id y el
 * secreto que entrega la infraestructura (CANVAS_EDITOR_CLIENT_ID y CANVAS_EDITOR_CLIENT_SECRET, este último desde
 * Secrets Manager). El editor inicia sesión con usuario y contraseña de Drupal (grant password) y renueva el token
 * con refresh_token.
 *
 * Uso: drush php:script scripts/configurar-canvas.php
 */

use Drupal\consumers\Entity\Consumer;

$cliente = (string) getenv('CANVAS_EDITOR_CLIENT_ID');
$secreto = (string) getenv('CANVAS_EDITOR_CLIENT_SECRET');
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
