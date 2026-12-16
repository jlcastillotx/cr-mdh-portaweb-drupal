<?php

declare(strict_types=1);

use Drupal\Core\Config\Config;
use Drupal\canvas\Entity\Component;
use Drupal\canvas\Entity\Page;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

$secret = bin2hex(random_bytes(40));
$audience = 'nextjs-canvas-bridge-smoke-test';
$issuer = 'https://issuer.example.invalid/canvas-bridge-smoke';
$suffix = bin2hex(random_bytes(5));
$role_id = 'canvas_bridge_' . $suffix;
$denied_role_id = 'canvas_denied_' . $suffix;
$editor_subject = 'editor-' . $suffix;
$second_editor_subject = 'second-editor-' . $suffix;
$denied_subject = 'denied-' . $suffix;
$page_storage = \Drupal::entityTypeManager()->getStorage('canvas_page');
$workflow_config = \Drupal::configFactory()->getEditable('workflows.workflow.canvas_page_editorial');
$original_workflow_entity_types = $workflow_config->get('type_settings.entity_types') ?? [];
$user_storage = \Drupal::entityTypeManager()->getStorage('user');
$settings = \Drupal::configFactory()->getEditable('nextjs_canvas_bridge.settings');
\assert($settings instanceof Config);
$original_mappings = $settings->get('identity_mappings') ?? [];
$original_keys = getenv('NEXTJS_CANVAS_BRIDGE_KEYS');
$original_audience = getenv('NEXTJS_CANVAS_BRIDGE_AUDIENCE');
putenv('NEXTJS_CANVAS_BRIDGE_KEYS=' . json_encode(['smoke-' . $suffix => $secret], JSON_THROW_ON_ERROR));
putenv('NEXTJS_CANVAS_BRIDGE_AUDIENCE=' . $audience);

$role = NULL;
$denied_role = NULL;
$editor = NULL;
$second_editor = NULL;
$denied_editor = NULL;
$page = NULL;
$page_id = NULL;
$workflow_unassigned = FALSE;
$restore_workflow = static function () use (&$workflow_unassigned, $workflow_config, $original_workflow_entity_types): void {
  if (!$workflow_unassigned) {
    return;
  }
  $workflow_config->set('type_settings.entity_types', $original_workflow_entity_types)->save();
  \Drupal::entityTypeManager()->getStorage('workflow')->resetCache(['canvas_page_editorial']);
  \Drupal::service('entity_type.bundle.info')->clearCachedBundles();
  $workflow_unassigned = FALSE;
};
$assert = static function (bool $condition, string $message, ?Response $response = NULL): void {
  if (!$condition) {
    $detail = $response
      ? ' (HTTP ' . $response->getStatusCode() . ': ' . $response->getContent() . ')'
      : '';
    throw new \RuntimeException('Canvas bridge smoke test failed: ' . $message . $detail);
  }
  echo 'PASS: ' . $message . PHP_EOL;
};
$base64url = static fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
$send = static function (array $body, string $subject, ?string $token = NULL) use ($secret, $audience, $issuer, $suffix, $base64url): array {
  $path = '/api/canvas-bridge/pages/' . $body['pageId'];
  unset($body['pageId']);
  $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
  if ($token === NULL) {
    $now = \Drupal::time()->getRequestTime();
    $header = $base64url(json_encode(['alg' => 'HS256', 'kid' => 'smoke-' . $suffix, 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
    $claims = $base64url(json_encode([
      'iss' => $issuer,
      'sub' => $subject,
      'aud' => $audience,
      'iat' => $now,
      'exp' => $now + 60,
      'jti' => bin2hex(random_bytes(16)),
      'method' => 'PATCH',
      'path' => $path,
      'body_sha256' => hash('sha256', $json),
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $signing_input = $header . '.' . $claims;
    $token = $signing_input . '.' . $base64url(hash_hmac('sha256', $signing_input, $secret, TRUE));
  }
  $request = Request::create(
    'http://localhost' . $path,
    'PATCH',
    [],
    [],
    [],
    [
      'HTTP_X_CANVAS_BRIDGE_ASSERTION' => $token,
      'CONTENT_TYPE' => 'application/json',
    ],
    $json,
  );
  return [
    'response' => \Drupal::service('http_kernel')->handle($request),
    'token' => $token,
  ];
};
$send_read = static function (string $path, string $subject) use ($secret, $audience, $issuer, $suffix, $base64url): Response {
  $now = \Drupal::time()->getRequestTime();
  $body = '';
  $header = $base64url(json_encode(['alg' => 'HS256', 'kid' => 'smoke-' . $suffix, 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
  $claims = $base64url(json_encode([
    'iss' => $issuer,
    'sub' => $subject,
    'aud' => $audience,
    'iat' => $now,
    'exp' => $now + 60,
    'jti' => bin2hex(random_bytes(16)),
    'method' => 'GET',
    'path' => $path,
    'body_sha256' => hash('sha256', $body),
  ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
  $signing_input = $header . '.' . $claims;
  $token = $signing_input . '.' . $base64url(hash_hmac('sha256', $signing_input, $secret, TRUE));
  $request = Request::create(
    'http://localhost' . $path,
    'GET',
    [],
    [],
    [],
    ['HTTP_X_CANVAS_BRIDGE_ASSERTION' => $token],
    $body,
  );
  return \Drupal::service('http_kernel')->handle($request);
};

try {
  $role = Role::create(['id' => $role_id, 'label' => 'Canvas bridge smoke editor']);
  $role->grantPermission('edit canvas_page');
  $role->grantPermission('use canvas_page_editorial transition create_new_draft');
  $role->grantPermission('use canvas_page_editorial transition publish');
  $role->save();
  $denied_role = Role::create(['id' => $denied_role_id, 'label' => 'Canvas bridge smoke denied']);
  $denied_role->grantPermission('edit canvas_page');
  $denied_role->save();

  $editor = $user_storage->create([
    'name' => 'canvas_bridge_' . $suffix,
    'mail' => 'canvas_bridge_' . $suffix . '@example.invalid',
    'status' => 1,
    'roles' => [$role_id],
  ]);
  $editor->save();
  $second_editor = $user_storage->create([
    'name' => 'canvas_bridge_second_' . $suffix,
    'mail' => 'canvas_bridge_second_' . $suffix . '@example.invalid',
    'status' => 1,
    'roles' => [$role_id],
  ]);
  $second_editor->save();
  $denied_editor = $user_storage->create([
    'name' => 'canvas_denied_' . $suffix,
    'mail' => 'canvas_denied_' . $suffix . '@example.invalid',
    'status' => 1,
    'roles' => [$denied_role_id],
  ]);
  $denied_editor->save();
  $settings->set('identity_mappings', [
    ['issuer' => $issuer, 'subject' => $editor_subject, 'uid' => (int) $editor->id()],
    ['issuer' => $issuer, 'subject' => $second_editor_subject, 'uid' => (int) $second_editor->id()],
    ['issuer' => $issuer, 'subject' => $denied_subject, 'uid' => (int) $denied_editor->id()],
  ])->save();

  $page = Page::create([
    'title' => 'Canvas bridge smoke fixture ' . $suffix,
    'path' => NULL,
    'status' => TRUE,
    'components' => [],
    'moderation_state' => 'published',
  ]);
  $page->save();
  $page_id = (int) $page->id();
  $published_revision_id = (int) $page->getRevisionId();

  $workflow_unassigned = TRUE;
  $workflow_config->set('type_settings.entity_types', [])->save();
  \Drupal::entityTypeManager()->getStorage('workflow')->resetCache(['canvas_page_editorial']);
  \Drupal::service('entity_type.bundle.info')->clearCachedBundles();
  $missing_workflow = $send([
    'pageId' => $page_id,
    'action' => 'save_draft',
    'baseRevisionId' => $published_revision_id,
    'title' => 'Must not be written without a workflow',
  ], $editor_subject)['response'];
  $assert($missing_workflow->getStatusCode() === 503, 'missing moderation workflow fails closed', $missing_workflow);
  $assert((int) $page_storage->getLatestRevisionId((string) $page_id) === $published_revision_id, 'missing workflow creates no revision');
  $restore_workflow();

  $read = $send_read('/api/canvas-bridge/pages/' . $page_id, $editor_subject);
  $read_data = json_decode((string) $read->getContent(), TRUE);
  $assert($read->getStatusCode() === 200, 'mapped editor can read the latest Canvas revision', $read);
  $assert(
    is_array($read_data)
      && $read_data['revisionId'] === $published_revision_id
      && $read_data['components'] === [],
    'page read returns revision metadata and the native component-tree array',
  );

  $authenticated_read = $send_read('/api/canvas-bridge/pages/' . $page_id, (string) $editor->uuid());
  $assert(
    $authenticated_read->getStatusCode() === 200,
    'authenticated Drupal user UUID resolves without an identity mapping',
    $authenticated_read,
  );

  $list = $send_read('/api/canvas-bridge/pages-list/0', $editor_subject);
  $list_data = json_decode((string) $list->getContent(), TRUE);
  $assert($list->getStatusCode() === 200, 'mapped editor can list editable Canvas pages', $list);
  $assert(
    is_array($list_data)
      && in_array($page_id, array_column($list_data['items'] ?? [], 'id'), TRUE),
    'page listing includes the authorized Canvas page',
  );

  $unmapped_read = $send_read('/api/canvas-bridge/pages/' . $page_id, 'unmapped-' . $suffix);
  $assert($unmapped_read->getStatusCode() === 403, 'unmapped editor cannot read a Canvas page', $unmapped_read);

  $draft_body = [
    'pageId' => $page_id,
    'action' => 'save_draft',
    'baseRevisionId' => $published_revision_id,
    'title' => 'Canvas bridge smoke draft ' . $suffix,
  ];
  $draft_result = $send($draft_body, $editor_subject);
  $response = $draft_result['response'];
  $assert($response->getStatusCode() === 200, 'authorized editor can save a draft revision', $response);
  $latest_revision_id = (int) $page_storage->getLatestRevisionId((string) $page_id);
  $draft = $page_storage->loadRevision($latest_revision_id);
  $default_revision_id = (int) \Drupal::service('content_moderation.moderation_information')->getDefaultRevisionId('canvas_page', $page_id);
  $assert($latest_revision_id !== $published_revision_id, 'draft save creates a new revision');
  $assert($default_revision_id === $published_revision_id, 'draft save preserves the published revision');
  $assert(
    $draft->get('moderation_state')->value === 'draft' && (int) $draft->getRevisionUserId() === (int) $editor->id(),
    'draft revision has the draft state and mapped editor attribution',
  );

  $draft_read = $send_read('/api/canvas-bridge/pages/' . $page_id, $second_editor_subject);
  $draft_read_data = json_decode((string) $draft_read->getContent(), TRUE);
  $assert(
    $draft_read->getStatusCode() === 200
      && is_array($draft_read_data)
      && $draft_read_data['revisionId'] === $latest_revision_id
      && $draft_read_data['published'] === FALSE
      && $draft_read_data['moderationState'] === 'draft',
    'a second mapped editor can preview the unpublished latest revision',
    $draft_read,
  );

  $replay = $send($draft_body, $editor_subject, $draft_result['token'])['response'];
  $assert($replay->getStatusCode() === 409, 'replayed assertion is rejected', $replay);

  $denied = $send([
    'pageId' => $page_id,
    'action' => 'save_draft',
    'baseRevisionId' => $latest_revision_id,
    'title' => 'Denied content',
  ], $denied_subject)['response'];
  $assert($denied->getStatusCode() === 403, 'editor without transition permission is denied', $denied);
  $assert((int) $page_storage->getLatestRevisionId((string) $page_id) === $latest_revision_id, 'denied save creates no revision');

  $stale = $send([
    'pageId' => $page_id,
    'action' => 'save_draft',
    'baseRevisionId' => $published_revision_id,
    'title' => 'Stale content',
  ], $second_editor_subject)['response'];
  $assert($stale->getStatusCode() === 409, 'second editor stale base revision is rejected', $stale);
  $assert((int) $page_storage->getLatestRevisionId((string) $page_id) === $latest_revision_id, 'stale save creates no revision');

  $invalid = $send([
    'pageId' => $page_id,
    'action' => 'save_draft',
    'baseRevisionId' => $latest_revision_id,
    'components' => ['invalid component data'],
  ], $editor_subject)['response'];
  $assert($invalid->getStatusCode() === 422, 'invalid Canvas component data is rejected', $invalid);
  $assert((int) $page_storage->getLatestRevisionId((string) $page_id) === $latest_revision_id, 'invalid content creates no revision');

  $published = $send([
    'pageId' => $page_id,
    'action' => 'publish',
    'baseRevisionId' => $latest_revision_id,
  ], $editor_subject)['response'];
  $assert($published->getStatusCode() === 200, 'authorized editor can publish the draft', $published);
  $published_revision_id = (int) $page_storage->getLatestRevisionId((string) $page_id);
  $published_page = $page_storage->loadRevision($published_revision_id);
  $assert(
    $published_page->isDefaultRevision() && $published_page->get('moderation_state')->value === 'published',
    'publishing creates the default published revision',
  );

  $normalization_component = NULL;
  $normalization_input_name = NULL;
  $normalization_inputs = [];
  foreach (Component::loadMultiple() as $candidate) {
    $candidate_inputs = $candidate->getComponentSource()->getDefaultExplicitInput();
    foreach ($candidate_inputs as $name => $input) {
      if (
        is_array($input)
        && is_string($input['sourceType'] ?? NULL)
        && str_starts_with($input['sourceType'], 'static:')
      ) {
        $normalization_component = $candidate;
        $normalization_input_name = $name;
        $normalization_inputs = $candidate_inputs;
        break 2;
      }
    }
  }
  if ($normalization_component instanceof Component && is_string($normalization_input_name)) {
    $expanded_inputs = $normalization_inputs;
    $expected_collapsed_value = $expanded_inputs[$normalization_input_name]['value'];
    $expanded_components = [[
      'uuid' => \Drupal::service('uuid')->generate(),
      'component_id' => $normalization_component->id(),
      'component_version' => $normalization_component->getActiveVersion(),
      'inputs' => $expanded_inputs,
    ]];
    $normalized_save = $send([
      'pageId' => $page_id,
      'action' => 'save_draft',
      'baseRevisionId' => $published_revision_id,
      'components' => $expanded_components,
    ], $editor_subject)['response'];
    $assert($normalized_save->getStatusCode() === 200, 'save normalizes expanded default static inputs', $normalized_save);
    $published_revision_id = (int) $page_storage->getLatestRevisionId((string) $page_id);
    $normalized_read = $send_read('/api/canvas-bridge/pages/' . $page_id, $editor_subject);
    $normalized_data = json_decode((string) $normalized_read->getContent(), TRUE);
    $assert(
      $normalized_read->getStatusCode() === 200
        && ($normalized_data['components'][0]['inputs'][$normalization_input_name] ?? NULL) === $expected_collapsed_value,
      'page read returns collapsed static input values',
      $normalized_read,
    );
  }
  else {
    echo 'SKIP: no configured component has a default static input to test normalization.' . PHP_EOL;
  }
}
finally {
  $restore_workflow();
  $settings->set('identity_mappings', $original_mappings)->save();
  if ($page_id !== NULL) {
    $page = $page_storage->load($page_id);
    if ($page) {
      $page->delete();
    }
  }
  foreach ([$editor, $second_editor, $denied_editor] as $account) {
    if ($account instanceof UserInterface) {
      $loaded_account = $user_storage->load($account->id());
      if ($loaded_account) {
        $user_storage->delete([$loaded_account]);
      }
    }
  }
  foreach ([$role_id, $denied_role_id] as $id) {
    $loaded_role = Role::load($id);
    if ($loaded_role) {
      $loaded_role->delete();
    }
  }
  $original_keys === FALSE
    ? putenv('NEXTJS_CANVAS_BRIDGE_KEYS')
    : putenv('NEXTJS_CANVAS_BRIDGE_KEYS=' . $original_keys);
  $original_audience === FALSE
    ? putenv('NEXTJS_CANVAS_BRIDGE_AUDIENCE')
    : putenv('NEXTJS_CANVAS_BRIDGE_AUDIENCE=' . $original_audience);
}
