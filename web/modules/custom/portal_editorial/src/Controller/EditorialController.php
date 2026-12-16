<?php

namespace Drupal\portal_editorial\Controller;

use Drupal\Component\Utility\Xss;
use Drupal\Core\Controller\ControllerBase;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * API del portal de editores.
 *
 * Trabaja siempre sobre la última revisión del nodo (puede ser un borrador que va por delante de la versión
 * publicada). La versión publicada no cambia hasta que se aplica la transición "publish".
 * Quién hizo el cambio queda como autor de la revisión y en su mensaje. Con token de Drupal (Entra ID por Drupal)
 * el autor es la cuenta del propio editor; con la cuenta de servicio transitoria de dev, el mensaje lleva el correo
 * que envía el portal.
 */
class EditorialController extends ControllerBase {

  /**
   * Estados del flujo que se consideran pendientes de publicar.
   */
  private const PENDIENTES = ['draft', 'review'];

  /**
   * GET /api/editorial/nodo/{node}: última revisión, estado, transiciones e historial.
   */
  public function ver(NodeInterface $node): JsonResponse {
    $ultima = $this->ultimaRevision($node);
    return $this->json($this->describir($node, $ultima, TRUE));
  }

  /**
   * POST /api/editorial/nodo/{node}: guarda un borrador con título, resumen y cuerpo.
   *
   * Cuerpo JSON: {titulo, resumen, cuerpo, editor, comentario}.
   */
  public function guardar(NodeInterface $node, Request $request): JsonResponse {
    $datos = json_decode($request->getContent(), TRUE) ?: [];
    $editor = $this->editor($datos);
    if ($editor === '' || trim((string) ($datos['titulo'] ?? '')) === '') {
      return $this->json(['error' => 'Faltan titulo o editor.'], 422);
    }

    $revision = $this->ultimaRevision($node);
    $revision->setTitle($this->texto($datos['titulo']));
    if ($revision->hasField('body')) {
      $revision->set('body', [
        'value' => Xss::filterAdmin((string) ($datos['cuerpo'] ?? '')),
        'summary' => $this->texto($datos['resumen'] ?? ''),
        'format' => 'basic_html',
      ]);
    }
    $revision->set('moderation_state', 'draft');
    $this->nuevaRevision($revision, "Borrador guardado por $editor", $datos['comentario'] ?? '');

    if ($error = $this->validar($revision)) {
      return $this->json(['error' => $error], 422);
    }
    $revision->save();
    return $this->json($this->describir($node, $this->ultimaRevision($node), FALSE));
  }

  /**
   * POST /api/editorial/nodo/{node}/transicion: aplica una transición del flujo.
   *
   * Cuerpo JSON: {transicion, editor, comentario}.
   */
  public function transicion(NodeInterface $node, Request $request): JsonResponse {
    $datos = json_decode($request->getContent(), TRUE) ?: [];
    $editor = $this->editor($datos);
    $id = (string) ($datos['transicion'] ?? '');
    if ($editor === '' || $id === '') {
      return $this->json(['error' => 'Faltan transicion o editor.'], 422);
    }

    $revision = $this->ultimaRevision($node);
    $validas = $this->transiciones($revision);
    if (!isset($validas[$id])) {
      return $this->json(['error' => "La transición '$id' no está permitida desde el estado actual."], 409);
    }

    $revision->set('moderation_state', $validas[$id]['a']);
    $this->nuevaRevision($revision, $validas[$id]['etiqueta'] . " por $editor", $datos['comentario'] ?? '');
    if ($error = $this->validar($revision)) {
      return $this->json(['error' => $error], 422);
    }
    $revision->save();

    $resultado = $this->describir($node, $this->ultimaRevision($node), FALSE);
    $resultado['publicado_ahora'] = $validas[$id]['a'] === 'published';
    return $this->json($resultado);
  }

  /**
   * GET /api/editorial/pendientes: nodos cuya última revisión está en borrador o en revisión.
   */
  public function pendientes(): JsonResponse {
    $almacen = $this->entityTypeManager()->getStorage('node');
    $ids = $almacen->getQuery()
      ->latestRevision()
      ->accessCheck(FALSE)
      ->sort('changed', 'DESC')
      ->range(0, 200)
      ->execute();

    $lista = [];
    foreach ($almacen->loadMultipleRevisions(array_keys($ids)) as $revision) {
      $estado = $revision->hasField('moderation_state') ? $revision->get('moderation_state')->value : NULL;
      if (in_array($estado, self::PENDIENTES, TRUE)) {
        $lista[] = [
          'nid' => (int) $revision->id(),
          'tipo' => $revision->bundle(),
          'titulo' => $revision->label(),
          'estado' => $estado,
          'estado_etiqueta' => $this->etiquetaEstado($revision, $estado),
          'modificado' => date(DATE_ATOM, $revision->getChangedTime()),
          'mensaje' => (string) $revision->getRevisionLogMessage(),
        ];
      }
    }
    return $this->json(['pendientes' => array_slice($lista, 0, 50)]);
  }

  /**
   * GET /api/editorial/yo: el usuario de Drupal dueño del token (portal de editores con Entra ID).
   */
  public function yo(): JsonResponse {
    $cuenta = $this->currentUser();
    return $this->json([
      'uid' => (int) $cuenta->id(),
      'nombre' => $cuenta->getDisplayName(),
      'correo' => (string) $cuenta->getEmail(),
      'roles' => array_values($cuenta->getRoles(TRUE)),
    ]);
  }

  /**
   * Quién firma el cambio en el historial.
   *
   * Con token de usuario (oauth2) es siempre la cuenta de Drupal del editor. Con la cuenta de servicio de dev
   * (autenticación básica) es el correo que envía el portal.
   */
  private function editor(array $datos): string {
    $cuenta = $this->currentUser();
    if (in_array('portal_editor', $cuenta->getRoles(TRUE), TRUE)) {
      return $this->texto($datos['editor'] ?? '');
    }
    return $this->texto($cuenta->getEmail() ?: $cuenta->getDisplayName());
  }

  private function ultimaRevision(NodeInterface $node): NodeInterface {
    $almacen = $this->entityTypeManager()->getStorage('node');
    $vid = $almacen->getLatestRevisionId($node->id());
    /** @var \Drupal\node\NodeInterface $revision */
    $revision = $vid ? $almacen->loadRevision($vid) : $node;
    return $revision;
  }

  private function nuevaRevision(NodeInterface $revision, string $accion, $comentario): void {
    $comentario = $this->texto($comentario);
    $revision->setNewRevision(TRUE);
    $revision->setRevisionCreationTime(\Drupal::time()->getRequestTime());
    $revision->setRevisionUserId((int) $this->currentUser()->id());
    $revision->setRevisionLogMessage($comentario !== '' ? "$accion: $comentario" : $accion);
    $revision->setChangedTime(\Drupal::time()->getRequestTime());
  }

  /**
   * Transiciones válidas desde la revisión, indexadas por id.
   */
  private function transiciones(NodeInterface $revision): array {
    $validas = [];
    $servicio = \Drupal::service('content_moderation.state_transition_validation');
    foreach ($servicio->getValidTransitions($revision, $this->currentUser()) as $t) {
      $validas[$t->id()] = ['id' => $t->id(), 'etiqueta' => (string) $t->label(), 'a' => $t->to()->id()];
    }
    return $validas;
  }

  private function etiquetaEstado(NodeInterface $revision, ?string $estado): string {
    if (!$estado) {
      return '';
    }
    $flujo = \Drupal::service('content_moderation.moderation_information')->getWorkflowForEntity($revision);
    return $flujo && $flujo->getTypePlugin()->hasState($estado) ? (string) $flujo->getTypePlugin()->getState($estado)->label() : $estado;
  }

  private function describir(NodeInterface $node, NodeInterface $revision, bool $conHistorial): array {
    $estado = $revision->hasField('moderation_state') ? $revision->get('moderation_state')->value : NULL;
    $cuerpo = $revision->hasField('body') ? $revision->get('body')->first() : NULL;
    $datos = [
      'nid' => (int) $node->id(),
      'tipo' => $node->bundle(),
      'titulo' => $revision->label(),
      'resumen' => $cuerpo ? (string) $cuerpo->summary : '',
      'cuerpo' => $cuerpo ? (string) $cuerpo->value : '',
      'estado' => $estado,
      'estado_etiqueta' => $this->etiquetaEstado($revision, $estado),
      'hay_cambios_sin_publicar' => !$revision->isDefaultRevision(),
      'publicado' => $node->isPublished(),
      'modificado' => date(DATE_ATOM, $revision->getChangedTime()),
      'transiciones' => array_values(array_map(
        static fn(array $t) => ['id' => $t['id'], 'etiqueta' => $t['etiqueta'], 'a' => $t['a']],
        $this->transiciones($revision)
      )),
    ];
    if ($conHistorial) {
      $almacen = $this->entityTypeManager()->getStorage('node');
      $vids = array_slice(array_reverse($almacen->revisionIds($node)), 0, 10);
      $datos['historial'] = [];
      foreach ($almacen->loadMultipleRevisions($vids) as $r) {
        $e = $r->hasField('moderation_state') ? $r->get('moderation_state')->value : NULL;
        $datos['historial'][] = [
          'vid' => (int) $r->getRevisionId(),
          'fecha' => date(DATE_ATOM, (int) $r->getRevisionCreationTime()),
          'estado' => $e,
          'estado_etiqueta' => $this->etiquetaEstado($r, $e),
          'mensaje' => (string) $r->getRevisionLogMessage(),
        ];
      }
      usort($datos['historial'], static fn($a, $b) => $b['vid'] <=> $a['vid']);
    }
    return $datos;
  }

  private function validar(NodeInterface $revision): ?string {
    $violaciones = $revision->validate();
    if ($violaciones->count() === 0) {
      return NULL;
    }
    $mensajes = [];
    foreach ($violaciones as $v) {
      $mensajes[] = strip_tags((string) $v->getMessage());
    }
    return implode(' ', $mensajes);
  }

  private function texto($valor): string {
    return trim(strip_tags((string) $valor));
  }

  private function json(array $datos, int $estado = 200): JsonResponse {
    $respuesta = new JsonResponse($datos, $estado);
    $respuesta->headers->set('Cache-Control', 'no-store');
    return $respuesta;
  }

}
