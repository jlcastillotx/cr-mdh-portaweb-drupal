<?php

declare(strict_types=1);

namespace Drupal\nextjs_canvas_bridge;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class BridgeAssertionVerifier {

  private const int MAX_ASSERTION_TTL = 120;
  private const int CLOCK_SKEW = 30;

  public function __construct(
    private readonly KeyValueExpirableFactoryInterface $keyValueExpirableFactory,
    private readonly LockBackendInterface $lock,
    private readonly TimeInterface $time,
  ) {}

  public function verify(Request $request, string $raw_body): array|JsonResponse {
    $token = $request->headers->get('X-Canvas-Bridge-Assertion');
    if (!is_string($token) || !preg_match('/^[A-Za-z0-9._~-]+\.[A-Za-z0-9._~-]+\.[A-Za-z0-9._~-]+$/D', $token)) {
      return $this->error('A valid bridge assertion is required.', Response::HTTP_UNAUTHORIZED);
    }

    $segments = explode('.', $token);
    $header = $this->decodeJsonSegment($segments[0]);
    $claims = $this->decodeJsonSegment($segments[1]);
    $signature = $this->base64UrlDecode($segments[2]);
    if ($header === NULL
      || $claims === NULL
      || $signature === NULL
      || ($header['alg'] ?? NULL) !== 'HS256'
      || !is_string($header['kid'] ?? NULL)
      || (isset($header['typ']) && $header['typ'] !== 'JWT')
      || array_diff(array_keys($header), ['alg', 'kid', 'typ']) !== []) {
      return $this->error('The bridge assertion is invalid.', Response::HTTP_UNAUTHORIZED);
    }

    $keys_json = getenv('NEXTJS_CANVAS_BRIDGE_KEYS');
    $audience = getenv('NEXTJS_CANVAS_BRIDGE_AUDIENCE');
    if ($keys_json === FALSE || $audience === FALSE || $audience === '') {
      return $this->error('The Canvas bridge is not configured.', Response::HTTP_SERVICE_UNAVAILABLE);
    }
    try {
      $keys = json_decode($keys_json, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return $this->error('The Canvas bridge key configuration is invalid.', Response::HTTP_SERVICE_UNAVAILABLE);
    }
    $key = is_array($keys) ? ($keys[$header['kid']] ?? NULL) : NULL;
    if (!is_string($key) || strlen($key) < 32) {
      return $this->error('The Canvas bridge signing key is not configured.', Response::HTTP_SERVICE_UNAVAILABLE);
    }
    $expected_signature = hash_hmac('sha256', $segments[0] . '.' . $segments[1], $key, TRUE);
    if (!hash_equals($expected_signature, $signature)) {
      return $this->error('The bridge assertion signature is invalid.', Response::HTTP_UNAUTHORIZED);
    }

    $now = $this->time->getRequestTime();
    if (!is_string($claims['iss'] ?? NULL) || $claims['iss'] === ''
      || !is_string($claims['sub'] ?? NULL) || $claims['sub'] === ''
      || ($claims['aud'] ?? NULL) !== $audience
      || !is_int($claims['iat'] ?? NULL)
      || !is_int($claims['exp'] ?? NULL)
      || !is_string($claims['jti'] ?? NULL)
      || !preg_match('/^[A-Za-z0-9._~-]{16,128}$/D', $claims['jti'])
      || !is_string($claims['method'] ?? NULL)
      || !is_string($claims['path'] ?? NULL)
      || !is_string($claims['body_sha256'] ?? NULL)) {
      return $this->error('The bridge assertion claims are invalid.', Response::HTTP_UNAUTHORIZED);
    }
    if ($claims['iat'] > $now + self::CLOCK_SKEW
      || $claims['exp'] <= $now
      || $claims['exp'] <= $claims['iat']
      || $claims['exp'] - $claims['iat'] > self::MAX_ASSERTION_TTL) {
      return $this->error('The bridge assertion has expired or has an invalid lifetime.', Response::HTTP_UNAUTHORIZED);
    }
    if ($claims['method'] !== $request->getMethod()
      || $claims['path'] !== $request->getPathInfo()
      || !hash_equals(hash('sha256', $raw_body), $claims['body_sha256'])) {
      return $this->error('The bridge assertion is not bound to this request.', Response::HTTP_UNAUTHORIZED);
    }
    return $claims;
  }

  public function consume(string $issuer, string $jti, int $expires): bool {
    $replay_key = hash('sha256', $issuer . "\0" . $jti);
    $lock_name = 'nextjs_canvas_bridge:assertion:' . $replay_key;
    if (!$this->lock->acquire($lock_name, 5.0)) {
      return FALSE;
    }
    try {
      $store = $this->keyValueExpirableFactory->get('nextjs_canvas_bridge_replay');
      return $store->setWithExpireIfNotExists(
        $replay_key,
        TRUE,
        max(1, $expires + self::CLOCK_SKEW - $this->time->getRequestTime()),
      );
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  private function decodeJsonSegment(string $segment): ?array {
    $decoded = $this->base64UrlDecode($segment);
    if ($decoded === NULL) {
      return NULL;
    }
    try {
      $value = json_decode($decoded, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return NULL;
    }
    return is_array($value) && !array_is_list($value) ? $value : NULL;
  }

  private function base64UrlDecode(string $value): ?string {
    if ($value === '' || !preg_match('/^[A-Za-z0-9_-]+$/D', $value)) {
      return NULL;
    }
    $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), TRUE);
    return $decoded === FALSE ? NULL : $decoded;
  }

  private function error(string $message, int $status): JsonResponse {
    return new JsonResponse(['error' => $message], $status);
  }

}
