<?php

declare(strict_types=1);

namespace Drupal\authentication_user_mapping;

use Drupal\Core\Database\Connection;
use Drupal\Core\Lock\LockBackendInterface;

final class IdentityMappingStorage {

  public function __construct(
    private readonly Connection $database,
    private readonly LockBackendInterface $lock,
  ) {}

  /**
   * Loads the Drupal UID mapped to an exact issuer-subject pair.
   *
   * @return int|null
   *   The mapped UID, or NULL if the identity has no mapping.
   */
  public function findUid(string $issuer, string $subject): ?int {
    $record = $this->database->select('authentication_user_mapping', 'aum')
      ->fields('aum', ['issuer', 'subject', 'uid'])
      ->condition('identity_hash', $this->identityHash($issuer, $subject))
      ->execute()
      ->fetchAssoc();
    if ($record === FALSE) {
      return NULL;
    }

    if ($record['issuer'] !== $issuer || $record['subject'] !== $subject) {
      throw new \UnexpectedValueException('External identity hash collision detected.');
    }
    return (int) $record['uid'];
  }

  /**
   * Finds an identity mapping or creates its account and mapping atomically.
   *
   * @param callable(): int $create_account
   *   Callback that creates the Drupal account and returns its UID.
   *
   * @return array{uid: int, created: bool}
   *   The mapped UID and whether this call created the account and mapping.
   *
   * @throws \RuntimeException
   *   When an identity lock cannot be acquired.
   */
  public function resolveOrCreate(string $issuer, string $subject, callable $create_account): array {
    if ($issuer === '' || $subject === '') {
      throw new \InvalidArgumentException('Issuer and subject are required.');
    }

    $hash = $this->identityHash($issuer, $subject);
    $lock_name = 'authentication_user_mapping:identity:' . $hash;
    if (!$this->lock->acquire($lock_name, 5.0)) {
      throw new IdentityMappingLockException('Unable to reserve the external identity mapping.');
    }

    try {
      $existing_uid = $this->findUid($issuer, $subject);
      if ($existing_uid !== NULL) {
        return ['uid' => $existing_uid, 'created' => FALSE];
      }

      $transaction = $this->database->startTransaction();
      try {
        $uid = $create_account();
        if (!is_int($uid) || $uid < 1) {
          throw new \UnexpectedValueException('The account callback must return a positive Drupal UID.');
        }
        $this->database->insert('authentication_user_mapping')
          ->fields([
            'identity_hash' => $hash,
            'issuer' => $issuer,
            'subject' => $subject,
            'uid' => $uid,
          ])
          ->execute();
        $transaction->commitOrRelease();
        return ['uid' => $uid, 'created' => TRUE];
      }
      catch (\Throwable $exception) {
        $transaction->rollBack();
        throw $exception;
      }
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  private function identityHash(string $issuer, string $subject): string {
    return hash('sha256', $issuer . "\0" . $subject);
  }

}
