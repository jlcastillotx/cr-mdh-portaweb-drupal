<?php

declare(strict_types=1);

namespace Drupal\nextjs_canvas_bridge\Controller;

use Drupal\canvas\Entity\Page;
use Drupal\canvas\InvalidComponentInputsPropSourceException;
use Drupal\content_moderation\ModerationInformationInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\nextjs_canvas_bridge\BridgeAssertionVerifier;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class CanvasPageWriteController {

  private const int PAGE_LIST_LIMIT = 50;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly ModerationInformationInterface $moderationInformation,
    private readonly LockBackendInterface $lock,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly BridgeAssertionVerifier $assertionVerifier,
  ) {}

  public function read(Request $request, string $canvas_page_id): JsonResponse {
    $account = $this->authenticateReadRequest($request);
    if ($account instanceof JsonResponse) {
      return $account;
    }

    $this->accountSwitcher->switchTo($account);
    try {
      $page = $this->loadLatestPage($canvas_page_id);
      if ($page instanceof JsonResponse) {
        return $page;
      }
      if (!$this->canEditPage($page)) {
        return $this->error('The mapped Drupal user may not edit this page.', Response::HTTP_FORBIDDEN);
      }
      return new JsonResponse($this->pageData($page));
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
  }

  public function list(Request $request, string $offset): JsonResponse {
    $account = $this->authenticateReadRequest($request);
    if ($account instanceof JsonResponse) {
      return $account;
    }

    $parsed_offset = filter_var($offset, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if ($parsed_offset === FALSE) {
      return $this->error('The page-list offset is invalid.', Response::HTTP_BAD_REQUEST);
    }

    $this->accountSwitcher->switchTo($account);
    try {
      $storage = $this->entityTypeManager->getStorage('canvas_page');
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->sort('changed', 'DESC')
        ->range($parsed_offset, self::PAGE_LIST_LIMIT)
        ->execute();
      $items = [];
      foreach ($ids as $id) {
        $latest_revision_id = $storage->getLatestRevisionId((string) $id);
        if ($latest_revision_id === FALSE || $latest_revision_id === NULL) {
          continue;
        }
        $page = $storage->loadRevision($latest_revision_id);
        if (!$page instanceof Page || !$this->canEditPage($page)) {
          continue;
        }
        $data = $this->pageData($page);
        unset($data['components']);
        $items[] = $data;
      }
      return new JsonResponse([
        'items' => $items,
        'nextOffset' => count($ids) === self::PAGE_LIST_LIMIT
          ? $parsed_offset + self::PAGE_LIST_LIMIT
          : NULL,
      ]);
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
  }

  private function authenticateReadRequest(Request $request): UserInterface|JsonResponse {
    if ($request->getQueryString() !== NULL) {
      return $this->error('Query parameters are not supported.', Response::HTTP_BAD_REQUEST);
    }
    $raw_body = $request->getContent();
    if ($raw_body !== '') {
      return $this->error('GET requests must not include a body.', Response::HTTP_BAD_REQUEST);
    }

    $claims = $this->assertionVerifier->verify($request, $raw_body);
    if ($claims instanceof JsonResponse) {
      return $claims;
    }

    $account = $this->resolveEditor($claims['iss'], $claims['sub']);
    if ($account === NULL) {
      return $this->error('The authenticated editor is not mapped to an active Drupal user.', Response::HTTP_FORBIDDEN);
    }
    if (!$this->assertionVerifier->consume($claims['iss'], $claims['jti'], $claims['exp'])) {
      return $this->error('The assertion has already been used or could not be reserved.', Response::HTTP_CONFLICT);
    }
    return $account;
  }

  private function loadLatestPage(string $canvas_page_id): Page|JsonResponse {
    $storage = $this->entityTypeManager->getStorage('canvas_page');
    $latest_revision_id = $storage->getLatestRevisionId($canvas_page_id);
    if ($latest_revision_id === FALSE || $latest_revision_id === NULL) {
      return $this->error('Canvas page was not found.', Response::HTTP_NOT_FOUND);
    }
    $page = $storage->loadRevision($latest_revision_id);
    if (!$page instanceof Page) {
      return $this->error('Latest Canvas page revision could not be loaded.', Response::HTTP_NOT_FOUND);
    }
    return $page;
  }

  private function canEditPage(Page $page): bool {
    if (!$page->access('update')) {
      return FALSE;
    }
    foreach (['title', 'components', 'description', 'page_variant', 'path'] as $field_name) {
      if (!$page->hasField($field_name) || $page->get($field_name)->access('edit', NULL, TRUE)->isForbidden()) {
        return FALSE;
      }
    }
    return TRUE;
  }

  private function pageData(Page $page): array {
    $this->optimizeComponentInputs($page);
    $component_items = $page->get('components');
    $components = $component_items->getValue();
    foreach ($components as &$component) {
      $inputs = json_decode($component['inputs'], FALSE, 512, JSON_THROW_ON_ERROR);
      $component['inputs'] = $inputs === [] ? (object) [] : $inputs;
    }
    unset($component);

    return [
      'id' => (int) $page->id(),
      'revisionId' => (int) $page->getRevisionId(),
      'title' => (string) $page->get('title')->value,
      'description' => (string) ($page->get('description')->value ?? ''),
      'components' => $components,
      'pageVariant' => (string) ($page->get('page_variant')->value ?? ''),
      'path' => (string) ($page->get('path')->first()?->getValue()['alias'] ?? ''),
      'published' => $page->isPublished(),
      'moderationState' => (string) ($page->get('moderation_state')->value ?? ''),
    ];
  }

  private function optimizeComponentInputs(Page $page): void {
    foreach ($page->get('components') as $component_item) {
      try {
        $component_item->optimizeInputs();
      }
      catch (InvalidComponentInputsPropSourceException) {
        // Leave invalid sources for Canvas validation to report.
      }
    }
  }

  public function write(Request $request, string $canvas_page_id): JsonResponse {
    if ($request->getQueryString() !== NULL) {
      return $this->error('Query parameters are not supported.', Response::HTTP_BAD_REQUEST);
    }

    $raw_body = $request->getContent();
    $claims_result = $this->assertionVerifier->verify($request, $raw_body);
    if ($claims_result instanceof JsonResponse) {
      return $claims_result;
    }

    try {
      $body = json_decode($raw_body, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return $this->error('Request body must be valid JSON.', Response::HTTP_BAD_REQUEST);
    }
    if (!is_array($body) || array_is_list($body)) {
      return $this->error('Request body must be a JSON object.', Response::HTTP_BAD_REQUEST);
    }

    $allowed_keys = [
      'action',
      'baseRevisionId',
      'title',
      'components',
      'description',
      'pageVariant',
      'path',
    ];
    $unexpected_keys = array_diff(array_keys($body), $allowed_keys);
    if ($unexpected_keys !== []) {
      return $this->error('Request contains unsupported fields.', Response::HTTP_BAD_REQUEST);
    }
    if (!isset($body['action']) || !in_array($body['action'], ['save_draft', 'publish'], TRUE)) {
      return $this->error('Action must be save_draft or publish.', Response::HTTP_BAD_REQUEST);
    }
    if (!isset($body['baseRevisionId']) || !is_int($body['baseRevisionId']) || $body['baseRevisionId'] < 1) {
      return $this->error('A positive baseRevisionId is required.', Response::HTTP_BAD_REQUEST);
    }
    $editable_fields = ['title', 'components', 'description', 'pageVariant', 'path'];
    $provided_fields = array_intersect($editable_fields, array_keys($body));
    if ($body['action'] === 'save_draft' && $provided_fields === []) {
      return $this->error('At least one editable field is required to save a draft.', Response::HTTP_BAD_REQUEST);
    }
    if ($body['action'] === 'publish' && $provided_fields !== []) {
      return $this->error('Publishing cannot include content changes; save a draft first.', Response::HTTP_BAD_REQUEST);
    }
    if (isset($body['components']) && !is_array($body['components'])) {
      return $this->error('components must be an array.', Response::HTTP_BAD_REQUEST);
    }
    if (isset($body['title']) && !is_string($body['title'])) {
      return $this->error('title must be a string.', Response::HTTP_BAD_REQUEST);
    }
    if (isset($body['description']) && !is_string($body['description'])) {
      return $this->error('description must be a string.', Response::HTTP_BAD_REQUEST);
    }
    if (isset($body['pageVariant']) && !is_string($body['pageVariant'])) {
      return $this->error('pageVariant must be a string.', Response::HTTP_BAD_REQUEST);
    }
    if (isset($body['path']) && !is_string($body['path'])) {
      return $this->error('path must be a string.', Response::HTTP_BAD_REQUEST);
    }

    $account = $this->resolveEditor($claims_result['iss'], $claims_result['sub']);
    if ($account === NULL) {
      return $this->error('The authenticated editor is not mapped to an active Drupal user.', Response::HTTP_FORBIDDEN);
    }
    if (!$this->assertionVerifier->consume($claims_result['iss'], $claims_result['jti'], $claims_result['exp'])) {
      return $this->error('The assertion has already been used or could not be reserved.', Response::HTTP_CONFLICT);
    }

    $lock_name = 'nextjs_canvas_bridge:page:' . $canvas_page_id;
    if (!$this->lock->acquire($lock_name, 30.0)) {
      return $this->error('The page is currently being saved; retry with a fresh assertion.', Response::HTTP_CONFLICT);
    }
    $this->accountSwitcher->switchTo($account);
    try {
      return $this->saveAsEditor($canvas_page_id, $body, $account);
    }
    finally {
      $this->accountSwitcher->switchBack();
      $this->lock->release($lock_name);
    }
  }

  private function saveAsEditor(string $canvas_page_id, array $body, UserInterface $account): JsonResponse {
    if (!$this->moduleHandler->moduleExists('content_moderation')) {
      return $this->error('Content Moderation is required for Canvas page writes.', Response::HTTP_SERVICE_UNAVAILABLE);
    }

    $storage = $this->entityTypeManager->getStorage('canvas_page');
    $latest_revision_id = $storage->getLatestRevisionId($canvas_page_id);
    if ($latest_revision_id === FALSE || $latest_revision_id === NULL) {
      return $this->error('Canvas page was not found.', Response::HTTP_NOT_FOUND);
    }
    $page = $storage->loadRevision($latest_revision_id);
    if ($page === NULL) {
      return $this->error('Latest Canvas page revision could not be loaded.', Response::HTTP_NOT_FOUND);
    }
    if ((int) $latest_revision_id !== $body['baseRevisionId']) {
      return new JsonResponse([
        'error' => 'The page has a newer revision.',
        'latestRevisionId' => (int) $latest_revision_id,
      ], Response::HTTP_CONFLICT);
    }
    if (!$page->access('update')) {
      return $this->error('The mapped Drupal user may not update this page.', Response::HTTP_FORBIDDEN);
    }
    if (!$page->hasField('moderation_state')) {
      return $this->error('No moderation workflow is assigned to Canvas pages.', Response::HTTP_SERVICE_UNAVAILABLE);
    }

    $workflow = $this->moderationInformation->getWorkflowForEntity($page);
    if ($workflow === NULL) {
      return $this->error('No moderation workflow is assigned to this Canvas page.', Response::HTTP_SERVICE_UNAVAILABLE);
    }
    $workflow_type = $workflow->getTypePlugin();
    $target_state_id = $body['action'] === 'save_draft' ? 'draft' : 'published';
    if (!$workflow_type->hasState($target_state_id)) {
      return $this->error('The Canvas page workflow is missing a required moderation state.', Response::HTTP_SERVICE_UNAVAILABLE);
    }
    $current_state_id = $page->get('moderation_state')->value;
    if (!is_string($current_state_id) || $current_state_id === '') {
      $current_state_id = $page->isPublished() ? 'published' : $workflow_type->getInitialState()->id();
    }
    if (!$workflow_type->hasState($current_state_id) || !$workflow_type->hasTransitionFromStateToState($current_state_id, $target_state_id)) {
      return $this->error('The requested moderation transition is not configured for this page.', Response::HTTP_CONFLICT);
    }
    $transition = $workflow_type->getTransitionFromStateToState($current_state_id, $target_state_id);
    $transition_permission = 'use ' . $workflow->id() . ' transition ' . $transition->id();
    if (!$account->hasPermission($transition_permission)) {
      return $this->error('The mapped Drupal user may not perform this moderation transition.', Response::HTTP_FORBIDDEN);
    }

    $field_map = [
      'title' => 'title',
      'components' => 'components',
      'description' => 'description',
      'pageVariant' => 'page_variant',
      'path' => 'path',
    ];
    foreach ($field_map as $request_field => $entity_field) {
      if (!array_key_exists($request_field, $body)) {
        continue;
      }
      if (!$page->hasField($entity_field)) {
        return $this->error('Canvas page is missing a required content field.', Response::HTTP_SERVICE_UNAVAILABLE);
      }
      $field_access = $page->get($entity_field)->access('edit', NULL, TRUE);
      if ($field_access->isForbidden()) {
        return $this->error('The mapped Drupal user may not edit field ' . $entity_field . '.', Response::HTTP_FORBIDDEN);
      }
      $value = $body[$request_field];
      if ($request_field === 'pageVariant') {
        $value = $value !== '' ? $value : NULL;
      }
      elseif ($request_field === 'path') {
        $existing_pid = $page->get('path')->first()?->getValue()['pid'] ?? NULL;
        $value = ['alias' => $value, 'pid' => $existing_pid];
      }
      $page->set($entity_field, $value);
    }

    $page->set('moderation_state', $target_state_id);
    $page->setNewRevision(TRUE);
    $page->setRevisionUserId((int) $account->id());
    $page->setRevisionLogMessage($body['action'] === 'save_draft' ? 'Saved from Next.js editor.' : 'Published from Next.js editor.');
    $this->optimizeComponentInputs($page);
    $violations = $page->validate();
    if ($violations->count() > 0) {
      $errors = [];
      foreach ($violations as $violation) {
        $errors[] = [
          'field' => (string) $violation->getPropertyPath(),
          'message' => (string) $violation->getMessage(),
        ];
      }
      return new JsonResponse(['error' => 'Canvas page validation failed.', 'violations' => $errors], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    $page->save();
    return new JsonResponse([
      'id' => (int) $page->id(),
      'revisionId' => (int) $page->getRevisionId(),
      'published' => $page->isPublished(),
      'moderationState' => $page->get('moderation_state')->value,
    ]);
  }

  private function resolveEditor(string $issuer, string $subject): ?UserInterface {
    $users = $this->entityTypeManager->getStorage('user')->loadByProperties(['uuid' => $subject]);
    if ($users !== []) {
      $user = reset($users);
      return $user instanceof UserInterface && $user->isActive() ? $user : NULL;
    }

    $mappings = $this->configFactory->get('nextjs_canvas_bridge.settings')->get('identity_mappings') ?? [];
    if (!is_array($mappings)) {
      return NULL;
    }
    $mapped_uid = NULL;
    foreach ($mappings as $mapping) {
      if (!is_array($mapping)
        || ($mapping['issuer'] ?? NULL) !== $issuer
        || ($mapping['subject'] ?? NULL) !== $subject
        || !is_int($mapping['uid'] ?? NULL)
        || $mapping['uid'] < 1) {
        continue;
      }
      $uid = $mapping['uid'];
      if ($mapped_uid !== NULL && $mapped_uid !== $uid) {
        return NULL;
      }
      $mapped_uid = $uid;
    }
    if ($mapped_uid === NULL) {
      return NULL;
    }
    $user = $this->entityTypeManager->getStorage('user')->load($mapped_uid);
    return $user instanceof UserInterface && $user->isActive() ? $user : NULL;
  }

  private function error(string $message, int $status): JsonResponse {
    return new JsonResponse(['error' => $message], $status);
  }

}
