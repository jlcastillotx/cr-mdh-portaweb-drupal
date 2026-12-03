<?php

/**
 * @file
 * Flujo editorial y cuenta de servicio del portal de editores. Idempotente.
 *
 *   drush php:script scripts/configurar-editorial.php
 *
 * - Workflow "editorial" (content_moderation) en Página y Artículo, con los estados
 *   Borrador -> En revisión -> Publicado (y Archivado).
 * - Rol portal_editor y usuario de servicio portal.editor (contraseña: DRUPAL_WRITE_TOKEN, Secrets Manager).
 *   Next.js editor escribe con ese usuario por la API de portal_editorial (autenticación básica, solo :8081).
 * - Portada de Drupal -> /user/login: Drupal es headless; su interfaz es solo para administradores.
 */

use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\workflows\Entity\Workflow;

$cuenta = getenv('DRUPAL_EDITOR_USER') ?: 'portal.editor';
$clave = getenv('DRUPAL_WRITE_TOKEN') ?: '';

// Flujo editorial.
$flujo = Workflow::load('editorial');
if (!$flujo) {
  throw new \RuntimeException('Falta el workflow editorial: aplique la recipe editorial_workflow antes de este script.');
}
$tipo = $flujo->getTypePlugin();
$estados = ['draft' => ['Borrador', -5], 'review' => ['En revisión', -2], 'published' => ['Publicado', 0], 'archived' => ['Archivado', 5]];
foreach ($estados as $id => [$etiqueta, $peso]) {
  if (!$tipo->hasState($id)) {
    $tipo->addState($id, $etiqueta);
  }
  $tipo->setStateLabel($id, $etiqueta);
  $tipo->setStateWeight($id, $peso);
}
$transiciones = [
  'create_new_draft' => ['Guardar borrador', ['draft', 'published'], 'draft', 0],
  'submit_review' => ['Enviar a revisión', ['draft'], 'review', 1],
  'reject' => ['Devolver a borrador', ['review'], 'draft', 2],
  'publish' => ['Aprobar y publicar', ['draft', 'review', 'published'], 'published', 3],
  'archive' => ['Archivar', ['published'], 'archived', 4],
  'archived_draft' => ['Restaurar como borrador', ['archived'], 'draft', 5],
  'archived_published' => ['Restaurar publicado', ['archived'], 'published', 6],
];
foreach ($transiciones as $id => [$etiqueta, $desde, $a, $peso]) {
  if ($tipo->hasTransition($id)) {
    $tipo->setTransitionFromStates($id, $desde);
    $tipo->setTransitionLabel($id, $etiqueta);
    $tipo->setTransitionWeight($id, $peso);
  }
  else {
    $tipo->addTransition($id, $etiqueta, $desde, $a, $peso);
  }
}
foreach (['page', 'article'] as $bundle) {
  if (!$tipo->appliesToEntityTypeAndBundle('node', $bundle)) {
    $tipo->addEntityTypeAndBundle('node', $bundle);
  }
}
$flujo->set('label', 'Flujo editorial del portal');
$flujo->save();
echo "Flujo editorial: Borrador -> En revisión -> Publicado, en Página y Artículo.\n";

// Contenido que ya existía antes del flujo: si está publicado, su estado debe ser "Publicado". Si no, Drupal lo
// trata como borrador y el primer borrador nuevo lo despublicaría del sitio hasta aprobarlo.
$almacen = \Drupal::entityTypeManager()->getStorage('node');
$ids = $almacen->getQuery()->accessCheck(FALSE)->condition('type', ['page', 'article'], 'IN')->condition('status', 1)->execute();
$ajustados = 0;
foreach ($almacen->loadMultiple($ids) as $nodo) {
  $vid = $almacen->getLatestRevisionId($nodo->id());
  if ((int) $vid !== (int) $nodo->getRevisionId()) {
    // Ya tiene un borrador por delante de la versión publicada: el flujo ya está en uso.
    continue;
  }
  $estado = \Drupal::entityTypeManager()->getStorage('content_moderation_state')->getQuery()
    ->accessCheck(FALSE)->condition('content_entity_type_id', 'node')->condition('content_entity_id', $nodo->id())->count()->execute();
  if ($estado == 0) {
    $nodo->set('moderation_state', 'published');
    $nodo->setNewRevision(TRUE);
    $nodo->setRevisionLogMessage('Estado inicial del flujo editorial: publicado');
    $nodo->save();
    $ajustados++;
  }
}
echo "Contenido publicado existente marcado como Publicado: $ajustados.\n";

// Rol de la cuenta de servicio.
$rol = Role::load('portal_editor') ?: Role::create(['id' => 'portal_editor', 'label' => 'Cuenta de servicio del portal de editores']);
$permisos = [
  'access content', 'use portal editorial api', 'view any unpublished content', 'view latest version',
  'view all revisions', 'edit any page content', 'edit any article content', 'create page content',
  'create article content',
];
foreach (array_keys($transiciones) as $id) {
  $permisos[] = "use editorial transition $id";
}
foreach ($permisos as $permiso) {
  $rol->grantPermission($permiso);
}
$rol->save();

// Usuario de servicio (sin acceso a la interfaz: solo autenticación básica a la API).
if ($clave === '') {
  echo "AVISO: DRUPAL_WRITE_TOKEN vacío; no se crea ni actualiza la cuenta $cuenta.\n";
}
else {
  $usuario = user_load_by_name($cuenta) ?: User::create(['name' => $cuenta, 'mail' => "$cuenta@invalid.local"]);
  $usuario->setPassword($clave);
  $usuario->addRole('portal_editor');
  $usuario->activate();
  $usuario->save();
  echo "Cuenta de servicio $cuenta lista (rol portal_editor).\n";
}

// Drupal headless: la raíz lleva al inicio de sesión de administradores.
\Drupal::configFactory()->getEditable('system.site')->set('page.front', '/user/login')->save();
echo "Portada de Drupal: /user/login.\n";
