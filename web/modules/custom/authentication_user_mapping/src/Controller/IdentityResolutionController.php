<?php

declare(strict_types=1);

namespace Drupal\authentication_user_mapping\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\authentication_user_mapping\IdentityEmailConflictException;
use Drupal\authentication_user_mapping\IdentityMappingLockException;
use Drupal\authentication_user_mapping\IdentityMappingStorage;
use Drupal\nextjs_canvas_bridge\BridgeAssertionVerifier;
use Drupal\user\UserInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\user\PermissionHandlerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class IdentityResolutionController {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly BridgeAssertionVerifier $assertionVerifier,
    private readonly IdentityMappingStorage $mappingStorage,
    private readonly Connection $database,
    private readonly LockBackendInterface $lock,
    private readonly QueueFactory $queueFactory,
    private readonly AccountProxyInterface $currentUser,
    private readonly PermissionHandlerInterface $permissionHandler,
  ) {}

  public function permissions(): JsonResponse {
    if (!$this->currentUser->isAuthenticated()) {
      return $this->error('Authentication required.', Response::HTTP_UNAUTHORIZED);
    }

    $permissions = [];
    foreach ($this->permissionHandler->getPermissions() as $name => $permission) {
      if ($this->currentUser->hasPermission($name)) {
        $permissions[] = $name;
      }
    }
    sort($permissions, SORT_STRING);

    return new JsonResponse(['permissions' => $permissions]);
  }

  public function resolve(Request $request): JsonResponse {
    if ($request->getQueryString() !== NULL) {
      return $this->error('Query parameters are not supported.', Response::HTTP_BAD_REQUEST);
    }

    $raw_body = $request->getContent();
    $claims = $this->assertionVerifier->verify($request, $raw_body);
    if ($claims instanceof JsonResponse) {
      return $claims;
    }

    try {
      $body = json_decode($raw_body, FALSE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return $this->error('Request body must be valid JSON.', Response::HTTP_BAD_REQUEST);
    }
    if (!$body instanceof \stdClass) {
      return $this->error('Request body must be a JSON object.', Response::HTTP_BAD_REQUEST);
    }
    $body_values = get_object_vars($body);
    if (array_diff(array_keys($body_values), ['email']) !== []) {
      return $this->error('Request contains unsupported fields.', Response::HTTP_BAD_REQUEST);
    }
    $email = $body_values['email'] ?? NULL;
    if ($email !== NULL && (!is_string($email) || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === FALSE)) {
      return $this->error('email must be a valid email address.', Response::HTTP_BAD_REQUEST);
    }

    if (!$this->assertionVerifier->consume($claims['iss'], $claims['jti'], $claims['exp'])) {
      return $this->error('The assertion has already been used or could not be reserved.', Response::HTTP_CONFLICT);
    }

    try {
      $stored_uid = $this->mappingStorage->findUid($claims['iss'], $claims['sub']);
    }
    catch (\UnexpectedValueException) {
      return $this->error('The external identity mapping is inconsistent.', Response::HTTP_CONFLICT);
    }
    $legacy_uid = $this->findLegacyUid($claims['iss'], $claims['sub']);
    if ($legacy_uid instanceof JsonResponse) {
      return $legacy_uid;
    }
    if ($stored_uid !== NULL && $legacy_uid !== NULL && $stored_uid !== $legacy_uid) {
      return $this->error('The external identity has conflicting Drupal mappings.', Response::HTTP_CONFLICT);
    }
    $uid = $stored_uid ?? $legacy_uid;
    if ($uid !== NULL) {
      return $this->responseForUid($uid);
    }

    $email_lock = NULL;
    if ($email !== NULL) {
      $email_lock = 'authentication_user_mapping:email:' . hash('sha256', strtolower($email));
      if (!$this->lock->acquire($email_lock, 30.0)) {
        return $this->error('This email is being provisioned; retry with a fresh assertion.', Response::HTTP_CONFLICT);
      }
    }

    try {
      $result = $this->mappingStorage->resolveOrCreate(
        $claims['iss'],
        $claims['sub'],
        fn(): int => $this->createPendingAccount($claims['iss'], $claims['sub'], $email),
      );
    }
    catch (IdentityEmailConflictException) {
      return $this->error('The email is already assigned to another Drupal account.', Response::HTTP_CONFLICT);
    }
    catch (IdentityMappingLockException) {
      return $this->error('The external identity is being provisioned; retry with a fresh assertion.', Response::HTTP_CONFLICT);
    }
    catch (\UnexpectedValueException) {
      return $this->error('The external identity mapping could not be saved.', Response::HTTP_INTERNAL_SERVER_ERROR);
    }
    finally {
      if ($email_lock !== NULL) {
        $this->lock->release($email_lock);
      }
    }

    return $this->responseForUid($result['uid']);
  }

  private function createPendingAccount(string $issuer, string $subject, ?string $email): int {
    if ($email !== NULL) {
      $existing_uid = $this->database->select('users_field_data', 'u')
        ->fields('u', ['uid'])
        ->where('LOWER(u.mail) = :mail', [':mail' => strtolower($email)])
        ->range(0, 1)
        ->execute()
        ->fetchField();
      if ($existing_uid !== FALSE) {
        throw new IdentityEmailConflictException('The email is already assigned to another Drupal account.');
      }
    }

    $user_storage = $this->entityTypeManager->getStorage('user');
    $base_name = 'external_' . substr(hash('sha256', $issuer . "\0" . $subject), 0, 48);
    $name = $base_name;
    while ($user_storage->loadByProperties(['name' => $name]) !== []) {
      $name = substr($base_name, 0, 50) . '_' . bin2hex(random_bytes(4));
    }
    $values = [
      'name' => $name,
      'status' => 0,
    ];
    if ($email !== NULL) {
      $values['mail'] = $email;
    }
    $user = $user_storage->create($values);
    $user->save();
    $this->queueFactory
      ->get('authentication_user_mapping_notifications')
      ->createItem(['uid' => (int) $user->id()]);
    return (int) $user->id();
  }

  private function findLegacyUid(string $issuer, string $subject): int|JsonResponse|null {
    $mappings = $this->configFactory->get('nextjs_canvas_bridge.settings')->get('identity_mappings') ?? [];
    if (!is_array($mappings)) {
      return $this->error('Legacy identity mapping configuration is invalid.', Response::HTTP_SERVICE_UNAVAILABLE);
    }
    $uid = NULL;
    foreach ($mappings as $mapping) {
      if (!is_array($mapping)
        || ($mapping['issuer'] ?? NULL) !== $issuer
        || ($mapping['subject'] ?? NULL) !== $subject) {
        continue;
      }
      if (!is_int($mapping['uid'] ?? NULL) || $mapping['uid'] < 1) {
        return $this->error('Legacy identity mapping configuration is invalid.', Response::HTTP_SERVICE_UNAVAILABLE);
      }
      if ($uid !== NULL && $uid !== $mapping['uid']) {
        return $this->error('The external identity has conflicting Drupal mappings.', Response::HTTP_CONFLICT);
      }
      $uid = $mapping['uid'];
    }
    return $uid;
  }

  private function responseForUid(int $uid): JsonResponse {
    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    if (!$user instanceof UserInterface) {
      return $this->error('The external identity points to a missing Drupal account.', Response::HTTP_CONFLICT);
    }
    if (!$user->isActive()) {
      return new JsonResponse(['status' => 'pending', 'roles' => []]);
    }
    $roles = array_values(array_diff($user->getRoles(), ['anonymous', 'authenticated']));
    sort($roles, SORT_STRING);
    return new JsonResponse(['status' => 'active', 'roles' => $roles]);
  }

  private function error(string $message, int $status): JsonResponse {
    return new JsonResponse(['error' => $message], $status);
  }

}
