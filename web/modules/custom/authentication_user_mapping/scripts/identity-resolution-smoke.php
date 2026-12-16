<?php

declare(strict_types=1);

use Drupal\authentication_user_mapping\Controller\IdentityResolutionController;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class IdentityResolutionSmokeQueueFactory extends QueueFactory {

  public IdentityResolutionSmokeQueue $queue;

  public function __construct() {
    parent::__construct(\Drupal::service('settings'), \Drupal::getContainer());
    $this->queue = new IdentityResolutionSmokeQueue();
  }

  public function get($name, $reliable = FALSE): QueueInterface {
    return $this->queue;
  }

}

final class IdentityResolutionSmokeQueue implements QueueInterface {

  public array $items = [];

  public function createItem($data): int {
    $this->items[] = $data;
    return count($this->items);
  }

  public function numberOfItems(): int {
    return count($this->items);
  }

  public function claimItem($lease_time = 3600): bool {
    return FALSE;
  }

  public function deleteItem($item): void {}

  public function releaseItem($item): bool {
    return FALSE;
  }

  public function createQueue(): void {}

  public function deleteQueue(): void {
    $this->items = [];
  }

}

$container = \Drupal::getContainer();
$controller_service_id = IdentityResolutionController::class;
$original_controller = $container->get($controller_service_id);
$queue_factory = new IdentityResolutionSmokeQueueFactory();
$container->set(
  $controller_service_id,
  new IdentityResolutionController(
    \Drupal::entityTypeManager(),
    \Drupal::configFactory(),
    \Drupal::service('Drupal\nextjs_canvas_bridge\BridgeAssertionVerifier'),
    \Drupal::service('Drupal\authentication_user_mapping\IdentityMappingStorage'),
    \Drupal::database(),
    \Drupal::lock(),
    $queue_factory,
  ),
);

$settings = \Drupal::configFactory()->getEditable('nextjs_canvas_bridge.settings');
$original_mappings = $settings->get('identity_mappings') ?? [];
$mail_settings = \Drupal::configFactory()->getEditable('system.mail');
$original_mail_settings = $mail_settings->getRawData();
$site_settings = \Drupal::configFactory()->getEditable('system.site');
$original_site_settings = $site_settings->getRawData();
$original_collected_mail = \Drupal::state()->get('system.test_mail_collector');
$original_keys = getenv('NEXTJS_CANVAS_BRIDGE_KEYS');
$original_audience = getenv('NEXTJS_CANVAS_BRIDGE_AUDIENCE');
$suffix = bin2hex(random_bytes(8));
$issuer = 'https://issuer.example.invalid/identity-smoke-' . $suffix;
$audience = 'identity-smoke-' . $suffix;
$secret = bin2hex(random_bytes(32));
$key_id = 'identity-smoke-' . $suffix;
$path = '/api/authentication-user-mapping/resolve';
$user_storage = \Drupal::entityTypeManager()->getStorage('user');
$mapping_storage = \Drupal::service('Drupal\authentication_user_mapping\IdentityMappingStorage');
$created_user_ids = [];
$role_id = 'identity_smoke_' . $suffix;
$role = Role::create(['id' => $role_id, 'label' => 'Identity resolution smoke role']);
$role->save();
$assert = static function (bool $condition, string $message): void {
  if (!$condition) {
    throw new \RuntimeException('Identity resolution smoke test failed: ' . $message);
  }
  echo 'PASS: ' . $message . PHP_EOL;
};
$base64url = static fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
$make_token = static function (string $subject, string $body, array $extra_claims = []) use ($base64url, $audience, $issuer, $key_id, $secret, $path): string {
  $now = \Drupal::time()->getRequestTime();
  $header = $base64url(json_encode(['alg' => 'HS256', 'kid' => $key_id, 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
  $claims = $base64url(json_encode(array_replace([
    'iss' => $issuer,
    'sub' => $subject,
    'aud' => $audience,
    'iat' => $now,
    'exp' => $now + 60,
    'jti' => bin2hex(random_bytes(16)),
    'method' => 'POST',
    'path' => $path,
    'body_sha256' => hash('sha256', $body),
  ], $extra_claims), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
  $input = $header . '.' . $claims;
  return $input . '.' . $base64url(hash_hmac('sha256', $input, $secret, TRUE));
};
$send = static function (
  string $subject,
  string $body = '{}',
  ?string $token = NULL,
  string $query = '',
  array $extra_claims = [],
) use ($make_token, $path): Response {
  $token ??= $make_token($subject, $body, $extra_claims);
  $request = Request::create(
    'http://localhost' . $path . $query,
    'POST',
    [],
    [],
    [],
    ['HTTP_X_CANVAS_BRIDGE_ASSERTION' => $token],
    $body,
  );
  return \Drupal::service('http_kernel')->handle($request);
};
$decode = static fn(Response $response): array => json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
$create_user = static function (string $name, ?string $email = NULL, bool $active = FALSE, array $roles = []) use ($user_storage, &$created_user_ids): UserInterface {
  $values = ['name' => $name, 'status' => (int) $active, 'roles' => $roles];
  if ($email !== NULL) {
    $values['mail'] = $email;
  }
  $user = $user_storage->create($values);
  $user->save();
  $created_user_ids[] = (int) $user->id();
  return $user;
};

putenv('NEXTJS_CANVAS_BRIDGE_KEYS=' . json_encode([$key_id => $secret], JSON_THROW_ON_ERROR));
putenv('NEXTJS_CANVAS_BRIDGE_AUDIENCE=' . $audience);

try {
  $settings->set('identity_mappings', [])->save();
  $empty_subject = 'empty-' . $suffix;

  $missing_assertion = Request::create('http://localhost' . $path, 'POST', [], [], [], [], '{}');
  $missing_response = \Drupal::service('http_kernel')->handle($missing_assertion);
  $assert($missing_response->getStatusCode() === Response::HTTP_UNAUTHORIZED
    && $mapping_storage->findUid($issuer, $empty_subject) === NULL, 'a request without an assertion is rejected without provisioning an account');

  $invalid_subject = 'invalid-' . $suffix;
  $invalid_segments = explode('.', $make_token($invalid_subject, '{}'));
  $invalid_segments[2][0] = $invalid_segments[2][0] === 'a' ? 'b' : 'a';
  $invalid_token = implode('.', $invalid_segments);
  $assert($send($invalid_subject, '{}', $invalid_token)->getStatusCode() === Response::HTTP_UNAUTHORIZED
    && $mapping_storage->findUid($issuer, $invalid_subject) === NULL, 'an invalid signature is rejected without provisioning an account');

  $expired_subject = 'expired-' . $suffix;
  $expired_token = $make_token($expired_subject, '{}', ['exp' => \Drupal::time()->getRequestTime() - 1]);
  $assert($send($expired_subject, '{}', $expired_token)->getStatusCode() === Response::HTTP_UNAUTHORIZED
    && $mapping_storage->findUid($issuer, $expired_subject) === NULL, 'an expired assertion is rejected without provisioning an account');

  $bound_subject = 'bound-' . $suffix;
  $bound_token = $make_token($bound_subject, '{}');
  $assert($send($bound_subject, '{"email":"bound@example.invalid"}', $bound_token)->getStatusCode() === Response::HTTP_UNAUTHORIZED
    && $mapping_storage->findUid($issuer, $bound_subject) === NULL, 'an assertion bound to a different request body is rejected');

  $malformed_body = '{';
  $malformed_subject = 'malformed-' . $suffix;
  $assert($send($malformed_subject, $malformed_body)->getStatusCode() === Response::HTTP_BAD_REQUEST
    && $mapping_storage->findUid($issuer, $malformed_subject) === NULL, 'malformed JSON is rejected without provisioning an account');
  $assert($send('query-' . $suffix, '{}', NULL, '?unexpected=1')->getStatusCode() === Response::HTTP_BAD_REQUEST, 'query parameters are rejected');
  $assert($send('extra-field-' . $suffix, '{"roles":["admin"]}')->getStatusCode() === Response::HTTP_BAD_REQUEST, 'unsupported request fields are rejected');
  $assert($send('bad-email-' . $suffix, '{"email":"not-an-email"}')->getStatusCode() === Response::HTTP_BAD_REQUEST, 'invalid email addresses are rejected');

  $new_response = $send($empty_subject);
  $new_data = $decode($new_response);
  $new_mapping = $mapping_storage->findUid($issuer, $empty_subject);
  $new_user = $new_mapping === NULL ? NULL : $user_storage->load($new_mapping);
  $created_user_ids[] = $new_mapping;
  $assert($new_response->getStatusCode() === Response::HTTP_OK
    && $new_data === ['status' => 'pending', 'roles' => []]
    && $new_user instanceof UserInterface
    && !$new_user->isActive()
    && $new_user->getRoles() === ['authenticated'], 'an unknown identity without email creates an inactive roleless account');
  $assert($queue_factory->queue->numberOfItems() === 1, 'first-time provisioning queues one notification');

  $admin_email = 'identity-admin-' . $suffix . '@example.invalid';
  $mail_settings->set('interface.default', 'test_mail_collector')->save();
  $site_settings->set('mail', $admin_email)->save();
  \Drupal::state()->set('system.test_mail_collector', []);
  $worker = \Drupal::service('plugin.manager.queue_worker')
    ->createInstance('authentication_user_mapping_notifications');
  $worker->processItem($queue_factory->queue->items[0]);
  $collected_mail = \Drupal::state()->get('system.test_mail_collector', []);
  $mail_body = is_array($collected_mail[0]['body'] ?? NULL)
    ? implode("\n", $collected_mail[0]['body'])
    : (string) ($collected_mail[0]['body'] ?? '');
  $assert(count($collected_mail) === 1
    && $collected_mail[0]['to'] === $admin_email
    && str_contains($mail_body, '/user/' . $new_mapping . '/edit')
    && !str_contains($mail_body, $issuer)
    && !str_contains($mail_body, $secret), 'the queue worker sends the admin a review link without external identity secrets');

  $repeat_response = $send($empty_subject);
  $assert($decode($repeat_response) === ['status' => 'pending', 'roles' => []]
    && $queue_factory->queue->numberOfItems() === 1, 're-resolving a pending identity reuses its account and does not enqueue another notification');

  $email_subject = 'with-email-' . $suffix;
  $email = 'identity-' . $suffix . '@example.invalid';
  $email_response = $send($email_subject, json_encode(['email' => $email], JSON_THROW_ON_ERROR));
  $email_uid = $mapping_storage->findUid($issuer, $email_subject);
  $email_user = $email_uid === NULL ? NULL : $user_storage->load($email_uid);
  $created_user_ids[] = $email_uid;
  $assert($email_response->getStatusCode() === Response::HTTP_OK
    && $email_user instanceof UserInterface
    && $email_user->getEmail() === $email
    && !$email_user->isActive(), 'an optional verified email is stored on the pending account');

  $email_lock_subject = 'email-lock-' . $suffix;
  $email_lock_value = 'locked-' . $suffix . '@example.invalid';
  $email_lock_name = 'authentication_user_mapping:email:' . hash('sha256', strtolower($email_lock_value));
  $external_lock = new DatabaseLockBackend(\Drupal::database());
  $assert($external_lock->acquire($email_lock_name, 30.0), 'the email lock can be reserved for a contention test');
  try {
    $email_lock_response = $send($email_lock_subject, json_encode(['email' => $email_lock_value], JSON_THROW_ON_ERROR));
    $assert($email_lock_response->getStatusCode() === Response::HTTP_CONFLICT
      && $mapping_storage->findUid($issuer, $email_lock_subject) === NULL, 'email lock contention returns a conflict without creating an account');
  }
  finally {
    $external_lock->release($email_lock_name);
  }

  $stored_active_user = $create_user('identity-stored-active-' . $suffix, NULL, TRUE, [$role_id]);
  $stored_active_subject = 'stored-active-' . $suffix;
  $mapping_storage->resolveOrCreate($issuer, $stored_active_subject, static fn(): int => (int) $stored_active_user->id());
  $stored_active_response = $send($stored_active_subject);
  $assert($decode($stored_active_response) === ['status' => 'active', 'roles' => [$role_id]], 'a stored active mapping returns its current Drupal roles');

  $legacy_user = $create_user('identity-legacy-' . $suffix, NULL, TRUE, [$role_id]);
  $inactive_legacy_user = $create_user('identity-inactive-' . $suffix);
  $settings->set('identity_mappings', [
    ['issuer' => $issuer, 'subject' => 'legacy-' . $suffix, 'uid' => (int) $legacy_user->id()],
    ['issuer' => $issuer, 'subject' => 'inactive-legacy-' . $suffix, 'uid' => (int) $inactive_legacy_user->id()],
  ])->save();
  $legacy_response = $send('legacy-' . $suffix, '{}', NULL, '', ['roles' => ['admin']]);
  $legacy_data = $decode($legacy_response);
  $assert($legacy_data === ['status' => 'active', 'roles' => [$role_id]], 'legacy mappings return current Drupal roles and ignore external role claims');
  $inactive_response = $send('inactive-legacy-' . $suffix);
  $assert($decode($inactive_response) === ['status' => 'pending', 'roles' => []], 'inactive legacy mappings return pending without roles');

  $duplicate_email = 'existing-' . $suffix . '@example.invalid';
  $create_user('identity-existing-' . $suffix, $duplicate_email, TRUE);
  $duplicate_subject = 'duplicate-email-' . $suffix;
  $duplicate_response = $send($duplicate_subject, json_encode(['email' => strtoupper($duplicate_email)], JSON_THROW_ON_ERROR));
  $assert($duplicate_response->getStatusCode() === Response::HTTP_CONFLICT
    && $mapping_storage->findUid($issuer, $duplicate_subject) === NULL, 'an email assigned to another account causes a conflict without creating a mapping');

  $stored_user = $create_user('identity-stored-' . $suffix);
  $legacy_conflict_user = $create_user('identity-legacy-conflict-' . $suffix);
  $conflicting_subject = 'conflict-' . $suffix;
  $mapping_storage->resolveOrCreate(
    $issuer,
    $conflicting_subject,
    static fn(): int => (int) $stored_user->id(),
  );
  $settings->set('identity_mappings', [
    ['issuer' => $issuer, 'subject' => $conflicting_subject, 'uid' => (int) $legacy_conflict_user->id()],
  ])->save();
  $assert($send($conflicting_subject)->getStatusCode() === Response::HTTP_CONFLICT, 'conflicting stored and legacy mappings fail closed');

  $orphan_subject = 'orphan-' . $suffix;
  \Drupal::database()->insert('authentication_user_mapping')->fields([
    'identity_hash' => hash('sha256', $issuer . "\0" . $orphan_subject),
    'issuer' => $issuer,
    'subject' => $orphan_subject,
    'uid' => 2147483647,
  ])->execute();
  $settings->set('identity_mappings', [])->save();
  $assert($send($orphan_subject)->getStatusCode() === Response::HTTP_CONFLICT, 'a mapping to a missing Drupal account returns an explicit conflict');

  $replay_subject = 'replay-' . $suffix;
  $replay_token = $make_token($replay_subject, '{}');
  $first_replay_response = $send($replay_subject, '{}', $replay_token);
  $second_replay_response = $send($replay_subject, '{}', $replay_token);
  $assert($first_replay_response->getStatusCode() === Response::HTTP_OK
    && $second_replay_response->getStatusCode() === Response::HTTP_CONFLICT, 'a consumed assertion cannot be replayed');
}
finally {
  $settings->set('identity_mappings', $original_mappings)->save();
  $mail_settings->setData($original_mail_settings)->save();
  $site_settings->setData($original_site_settings)->save();
  if ($original_collected_mail === NULL) {
    \Drupal::state()->delete('system.test_mail_collector');
  }
  else {
    \Drupal::state()->set('system.test_mail_collector', $original_collected_mail);
  }
  $database = \Drupal::database();
  $database->delete('authentication_user_mapping')->condition('issuer', $issuer)->execute();
  foreach ($queue_factory->queue->items as $item) {
    if (isset($item['uid'])) {
      $created_user_ids[] = (int) $item['uid'];
    }
  }
  foreach (array_unique(array_filter($created_user_ids)) as $uid) {
    $user_storage->load($uid)?->delete();
  }
  $role->delete();
  $container->set($controller_service_id, $original_controller);
  putenv($original_keys === FALSE ? 'NEXTJS_CANVAS_BRIDGE_KEYS' : 'NEXTJS_CANVAS_BRIDGE_KEYS=' . $original_keys);
  putenv($original_audience === FALSE ? 'NEXTJS_CANVAS_BRIDGE_AUDIENCE' : 'NEXTJS_CANVAS_BRIDGE_AUDIENCE=' . $original_audience);
}
