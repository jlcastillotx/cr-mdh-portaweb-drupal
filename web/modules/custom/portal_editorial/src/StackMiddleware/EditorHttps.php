<?php

namespace Drupal\portal_editorial\StackMiddleware;

use Drupal\Core\Site\Settings;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Marca como https las peticiones que llegan por el dominio del portal de editores.
 *
 * La CDN termina TLS y entra al ALB editorial por HTTP, así que el ALB informa X-Forwarded-Proto: http. Sin
 * esto Drupal generaría URL http (dirección de retorno a Entra ID, redirecciones de OAuth) y cookies sin Secure.
 * El dominio llega por settings.php (EDITOR_URL_PUBLICA); el resto de los hosts no se toca.
 */
class EditorHttps implements HttpKernelInterface {

  public function __construct(
    protected HttpKernelInterface $httpKernel,
    protected Settings $settings,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
    $host = (string) $this->settings->get('portal_editor_host', '');
    // getHost() sin puerto: el ALB agrega el puerto del listener al Host cuando no es 80 ni 443.
    if ($host !== '' && strcasecmp($request->getHost(), $host) === 0) {
      $request->server->set('HTTPS', 'on');
      $request->server->set('SERVER_PORT', 443);
    }
    return $this->httpKernel->handle($request, $type, $catch);
  }

}
