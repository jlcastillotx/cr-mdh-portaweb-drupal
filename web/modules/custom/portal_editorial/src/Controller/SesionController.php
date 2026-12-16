<?php

namespace Drupal\portal_editorial\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\Site\Settings;
use Symfony\Component\HttpFoundation\Request;

/**
 * Cierre de sesión pedido por el portal de editores.
 */
class SesionController extends ControllerBase {

  /**
   * GET /portal/salir: cierra la sesión de Drupal y vuelve a la página de ingreso del portal.
   */
  public function salir(Request $request): TrustedRedirectResponse {
    if ($this->currentUser()->isAuthenticated()) {
      user_logout();
    }
    $host = (string) Settings::get('portal_editor_host', '');
    $destino = $host !== '' ? "https://$host/login" : $request->getSchemeAndHttpHost() . '/user/login';
    $respuesta = new TrustedRedirectResponse($destino, 303);
    $respuesta->getCacheableMetadata()->setCacheMaxAge(0);
    return $respuesta;
  }

}
