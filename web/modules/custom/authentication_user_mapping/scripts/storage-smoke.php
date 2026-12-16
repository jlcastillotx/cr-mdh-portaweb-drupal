<?php

declare(strict_types=1);

use Drupal\authentication_user_mapping\IdentityMappingStorage;
use Drupal\Core\Lock\DatabaseLockBackend;

$install_file = DRUPAL_ROOT . '/modules/custom/authentication_user_mapping/authentication_user_mapping.install';
$class_file = DRUPAL_ROOT . '/modules/custom/authentication_user_mapping/src/IdentityMappingStorage.php';
require_once $install_file;
require_once $class_file;

$database = \Drupal::database();
$schema = $database->schema();
$table = 'authentication_user_mapping';
$created_table = !$schema->tableExists($table);
if ($created_table) {
  $definition = authentication_user_mapping_schema()[$table];
  $schema->createTable($table, $definition);
}

$suffix = bin2hex(random_bytes(8));
$issuer = 'https://issuer.example.invalid/storage-smoke';
$subject = 'subject-' . $suffix;
$contended_subject = 'contended-' . $suffix;
$identity_hash = hash('sha256', $issuer . "\0" . $contended_subject);
$contended_lock = new DatabaseLockBackend($database);
$held_lock = FALSE;
$assert = static function (bool $condition, string $message): void {
  if (!$condition) {
    throw new \RuntimeException('Identity mapping storage smoke test failed: ' . $message);
  }
  echo 'PASS: ' . $message . PHP_EOL;
};

try {
  $storage = new IdentityMappingStorage($database, \Drupal::lock());
  $create_calls = 0;
  $created = $storage->resolveOrCreate($issuer, $subject, static function () use (&$create_calls): int {
    $create_calls++;
    return 987654321;
  });
  $assert($created === ['uid' => 987654321, 'created' => TRUE], 'first resolution creates and stores a mapping');
  $assert($storage->findUid($issuer, $subject) === 987654321, 'stored mapping resolves to its Drupal UID');

  $existing = $storage->resolveOrCreate($issuer, $subject, static function () use (&$create_calls): int {
    $create_calls++;
    return 987654322;
  });
  $assert($existing === ['uid' => 987654321, 'created' => FALSE] && $create_calls === 1, 'repeated identity resolution does not create a duplicate account');

  $assert($contended_lock->acquire('authentication_user_mapping:identity:' . $identity_hash, 5.0), 'test can reserve a second identity lock');
  $held_lock = TRUE;
  try {
    $storage->resolveOrCreate($issuer, $contended_subject, static function () use (&$create_calls): int {
      $create_calls++;
      return 987654323;
    });
    throw new \RuntimeException('Contended identity lock was unexpectedly acquired.');
  }
  catch (\RuntimeException $exception) {
    $assert($exception->getMessage() === 'Unable to reserve the external identity mapping.' && $create_calls === 1, 'contending resolution is rejected before creating another account');
  }
}
finally {
  if ($held_lock) {
    $contended_lock->release('authentication_user_mapping:identity:' . $identity_hash);
  }
  if ($schema->tableExists($table)) {
    $database->delete($table)
      ->condition('identity_hash', hash('sha256', $issuer . "\0" . $subject))
      ->execute();
    if ($created_table) {
      $schema->dropTable($table);
    }
  }
}
