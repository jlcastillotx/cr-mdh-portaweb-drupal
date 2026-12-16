<?php

declare(strict_types=1);

use Drupal\nextjs_canvas_bridge\BridgeAssertionVerifier;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

$secret = bin2hex(random_bytes(40));
$key_id = 'assertion-smoke-' . bin2hex(random_bytes(5));
$audience = 'nextjs-canvas-bridge-assertion-smoke';
$issuer = 'https://issuer.example.invalid/assertion-smoke';
$subject = 'subject-' . bin2hex(random_bytes(5));
$original_keys = getenv('NEXTJS_CANVAS_BRIDGE_KEYS');
$original_audience = getenv('NEXTJS_CANVAS_BRIDGE_AUDIENCE');
putenv('NEXTJS_CANVAS_BRIDGE_KEYS=' . json_encode([$key_id => $secret], JSON_THROW_ON_ERROR));
putenv('NEXTJS_CANVAS_BRIDGE_AUDIENCE=' . $audience);

$assert = static function (bool $condition, string $message): void {
  if (!$condition) {
    throw new \RuntimeException('Bridge assertion smoke test failed: ' . $message);
  }
  echo 'PASS: ' . $message . PHP_EOL;
};
$base64url = static fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
$create_token = static function (string $path, string $body) use ($secret, $key_id, $audience, $issuer, $subject, $base64url): string {
  $now = \Drupal::time()->getRequestTime();
  $header = $base64url(json_encode(['alg' => 'HS256', 'kid' => $key_id, 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
  $claims = $base64url(json_encode([
    'iss' => $issuer,
    'sub' => $subject,
    'aud' => $audience,
    'iat' => $now,
    'exp' => $now + 60,
    'jti' => bin2hex(random_bytes(16)),
    'method' => 'POST',
    'path' => $path,
    'body_sha256' => hash('sha256', $body),
  ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
  $signing_input = $header . '.' . $claims;
  return $signing_input . '.' . $base64url(hash_hmac('sha256', $signing_input, $secret, TRUE));
};
$create_request = static function (string $path, string $body, string $token): Request {
  return Request::create(
    'http://localhost' . $path,
    'POST',
    [],
    [],
    [],
    ['HTTP_X_CANVAS_BRIDGE_ASSERTION' => $token, 'CONTENT_TYPE' => 'application/json'],
    $body,
  );
};

try {
  $verifier = \Drupal::service(BridgeAssertionVerifier::class);
  \assert($verifier instanceof BridgeAssertionVerifier);
  $path = '/api/test/identity';
  $body = '{"email":"person@example.invalid"}';
  $token = $create_token($path, $body);
  $claims = $verifier->verify($create_request($path, $body, $token), $body);
  $assert(is_array($claims) && $claims['iss'] === $issuer && $claims['sub'] === $subject, 'valid assertion returns its identity claims');

  $path_mismatch = $verifier->verify($create_request('/api/other', $body, $token), $body);
  $assert($path_mismatch instanceof JsonResponse && $path_mismatch->getStatusCode() === Response::HTTP_UNAUTHORIZED, 'assertion bound to another path is rejected');

  $body_mismatch = $verifier->verify($create_request($path, '{"email":"other@example.invalid"}', $token), '{"email":"other@example.invalid"}');
  $assert($body_mismatch instanceof JsonResponse && $body_mismatch->getStatusCode() === Response::HTTP_UNAUTHORIZED, 'assertion bound to another body is rejected');

  $parts = explode('.', $token);
  $parts[2] = ($parts[2][0] === 'A' ? 'B' : 'A') . substr($parts[2], 1);
  $bad_signature = $verifier->verify($create_request($path, $body, implode('.', $parts)), $body);
  $assert($bad_signature instanceof JsonResponse && $bad_signature->getStatusCode() === Response::HTTP_UNAUTHORIZED, 'invalid signature is rejected');

  $fresh_claims = $verifier->verify($create_request($path, $body, $create_token($path, $body)), $body);
  $assert(is_array($fresh_claims), 'fresh assertion verifies before replay check');
  $assert($verifier->consume($fresh_claims['iss'], $fresh_claims['jti'], $fresh_claims['exp']), 'first assertion consumption succeeds');
  $assert(!$verifier->consume($fresh_claims['iss'], $fresh_claims['jti'], $fresh_claims['exp']), 'replayed assertion consumption is rejected');
}
finally {
  putenv($original_keys === FALSE ? 'NEXTJS_CANVAS_BRIDGE_KEYS' : 'NEXTJS_CANVAS_BRIDGE_KEYS=' . $original_keys);
  putenv($original_audience === FALSE ? 'NEXTJS_CANVAS_BRIDGE_AUDIENCE' : 'NEXTJS_CANVAS_BRIDGE_AUDIENCE=' . $original_audience);
}
