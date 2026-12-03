<?php

/**
 * @file
 * Contenido inicial del sitio público (portada del Ministerio de Hacienda) para dev.
 *
 * Idempotente: crea cada elemento solo si no existe (por título). Uso:
 *   drush php:script scripts/contenido-inicial.php
 *
 * Modelo que consume Next.js por JSON:API:
 *  - Página "Inicio" (page, sin promover): título y resumen del encabezado; cuerpo = aviso superior.
 *  - Trámites y servicios: páginas promovidas a portada (promote = 1), en el orden en que se crean.
 *  - Noticias: artículos (article), los más recientes primero.
 *  - Menú principal (main) y "Más detalle" (footer): enlaces de menú, expuestos por jsonapi_menu_items.
 * Los textos de cuerpo son de ejemplo para el entorno de desarrollo; los reemplaza el equipo editorial.
 */

use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;

$storage = \Drupal::entityTypeManager()->getStorage('node');
foreach (['page', 'article'] as $tipo) {
  if (!\Drupal\node\Entity\NodeType::load($tipo)) {
    throw new \RuntimeException("Falta el tipo de contenido '$tipo': ejecute primero scripts/instalar-drupal.sh.");
  }
}
$ejemplo = '<p><em>Contenido de ejemplo del entorno de desarrollo. El equipo editorial lo reemplaza desde Drupal.</em></p>';

$crear_nodo = static function (string $tipo, string $titulo, array $campos = []) use ($storage): Node {
  $existentes = $storage->loadByProperties(['type' => $tipo, 'title' => $titulo]);
  if ($existentes) {
    return reset($existentes);
  }
  $nodo = Node::create(['type' => $tipo, 'title' => $titulo, 'uid' => 1, 'status' => 1] + $campos);
  if ($nodo->hasField('moderation_state')) {
    // Con el flujo editorial activo, el contenido inicial nace publicado.
    $nodo->set('moderation_state', 'published');
  }
  $nodo->save();
  echo "  creado $tipo: $titulo\n";
  return $nodo;
};

$crear_enlace = static function (string $menu, string $titulo, string $uri, int $peso, string $descripcion = ''): void {
  $existentes = \Drupal::entityTypeManager()->getStorage('menu_link_content')
    ->loadByProperties(['menu_name' => $menu, 'title' => $titulo]);
  if ($existentes) {
    return;
  }
  MenuLinkContent::create([
    'menu_name' => $menu,
    'title' => $titulo,
    'link' => ['uri' => $uri],
    'weight' => $peso,
    'description' => $descripcion,
    'expanded' => FALSE,
  ])->save();
  echo "  creado enlace ($menu): $titulo\n";
};

// Sitio.
\Drupal::configFactory()->getEditable('system.site')
  ->set('name', 'Ministerio de Hacienda')
  ->set('slogan', 'República de Costa Rica')
  ->save();

echo "Página de inicio...\n";
$inicio = $crear_nodo('page', 'Inicio', [
  'promote' => 0,
  'body' => [
    'summary' => 'Trámites, servicios e información fiscal del Ministerio de Hacienda de Costa Rica, en un solo lugar.',
    'value' => '<p>Recuerde renovar cada 30 días las contraseñas de ingreso a los sistemas del Ministerio de Hacienda.</p>',
    'format' => 'basic_html',
  ],
]);

echo "Trámites y servicios...\n";
$servicios = [
  'TRIBU-CR' => 'Plataforma tributaria para declarar y pagar impuestos en línea.',
  'Información General' => 'Quiénes somos, estructura institucional y datos de contacto.',
  'Estudios y Proyecciones Fiscales' => 'Análisis, estudios y proyecciones de las finanzas públicas.',
  'Transparencia Institucional' => 'Información pública, rendición de cuentas y datos abiertos.',
  'Proyectos en Consulta Pública' => 'Proyectos normativos abiertos a observaciones de la ciudadanía.',
  'Gestión de Pagos Tesorería' => 'Servicios de la Tesorería Nacional para pagos y transferencias.',
  'Calendario de Salarios y Pensiones' => 'Fechas de pago de salarios y pensiones del sector público.',
  'Directorio' => 'Teléfonos y correos de las dependencias del Ministerio.',
];
$nids_servicio = [];
foreach ($servicios as $titulo => $resumen) {
  $nodo = $crear_nodo('page', $titulo, [
    'promote' => 1,
    'body' => ['summary' => $resumen, 'value' => "<p>$resumen</p>$ejemplo", 'format' => 'basic_html'],
  ]);
  $nids_servicio[$titulo] = $nodo->id();
}

echo "Noticias...\n";
$noticias = [
  ['Hacienda depositará este año cerca de ¢256 mil millones en aguinaldos', '2026-11-30 10:00'],
  ['Hacienda incorpora en las declaraciones de IVA y renta la identificación de los profesionales que las elaboran', '2026-11-26 10:00'],
  ['Hacienda exigirá registrar teléfonos vinculados a pagos por SINPE', '2026-11-24 10:00'],
  ['Costa Rica más cerca de obtener grado de inversión', '2026-11-19 11:00'],
  ['OCDE presenta estudio que orientará a Costa Rica en su transición hacia una nueva etapa de cooperación internacional', '2026-11-19 10:00'],
];
foreach ($noticias as [$titulo, $fecha]) {
  $marca = (new DateTimeImmutable($fecha, new DateTimeZone('America/Costa_Rica')))->getTimestamp();
  $crear_nodo('article', $titulo, [
    'created' => $marca,
    'changed' => $marca,
    'promote' => 0,
    'body' => ['summary' => '', 'value' => $ejemplo, 'format' => 'basic_html'],
  ]);
}

echo "Menú principal...\n";
// El enlace "Home" del perfil standard duplica "Inicio": se oculta.
$gestor_menu = \Drupal::service('plugin.manager.menu.link');
if ($gestor_menu->hasDefinition('standard.front_page')) {
  $gestor_menu->updateDefinition('standard.front_page', ['enabled' => FALSE]);
}
$crear_enlace('main', 'Inicio', 'internal:/', 0);
$crear_enlace('main', 'Trámites y servicios', 'internal:/#servicios', 1);
$crear_enlace('main', 'Noticias', 'internal:/#noticias', 2);
$crear_enlace('main', 'Transparencia', 'entity:node/' . $nids_servicio['Transparencia Institucional'], 3);
$crear_enlace('main', 'Contacto', 'internal:/#contacto', 4);

echo "Más detalle (menú footer)...\n";
$detalle = [
  'Hacienda Digital', 'Informe de Cifras Fiscales', 'Información para inversionistas',
  'Estadísticas Fiscales y de Deuda Pública', 'Sistema Integrado de Gestión de Administración Financiera (SIGAF)',
  'Trámites Contables', 'Contratación Pública', 'Documentos de interés',
];
foreach ($detalle as $peso => $titulo) {
  $nodo = $crear_nodo('page', $titulo, [
    'promote' => 0,
    'body' => ['summary' => '', 'value' => $ejemplo, 'format' => 'basic_html'],
  ]);
  $crear_enlace('footer', $titulo, 'entity:node/' . $nodo->id(), $peso);
}

echo "Contenido inicial listo (Inicio: nodo {$inicio->id()}).\n";
