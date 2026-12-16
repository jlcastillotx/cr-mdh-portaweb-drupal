<?php

declare(strict_types=1);

namespace Drupal\authentication_user_mapping\Plugin\QueueWorker;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

#[QueueWorker(
  id: 'authentication_user_mapping_notifications',
  title: new TranslatableMarkup('External identity pending-account notifications'),
  cron: ['time' => 30],
)]
final class PendingAccountNotification extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LanguageManagerInterface $languageManager,
    private readonly MailManagerInterface $mailManager,
    private readonly LoggerInterface $logger,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('config.factory'),
      $container->get('language_manager'),
      $container->get('plugin.manager.mail'),
      $container->get('logger.factory')->get('authentication_user_mapping'),
    );
  }

  public function processItem($data): void {
    if (!is_array($data) || !is_int($data['uid'] ?? NULL) || $data['uid'] < 1) {
      throw new \UnexpectedValueException('Pending-account notification queue data must contain a positive UID.');
    }

    $account = $this->entityTypeManager->getStorage('user')->load($data['uid']);
    if ($account === NULL) {
      $this->logger->warning('Skipped pending-account notification for deleted user @uid.', ['@uid' => $data['uid']]);
      return;
    }

    $recipient = $this->configFactory->get('system.site')->get('mail');
    if (!is_string($recipient) || filter_var($recipient, FILTER_VALIDATE_EMAIL) === FALSE) {
      throw new \RuntimeException('The site email address must be configured before pending-account notifications can be sent.');
    }

    $review_url = Url::fromRoute(
      'entity.user.edit_form',
      ['user' => $account->id()],
      ['absolute' => TRUE],
    )->toString();
    $langcode = $this->languageManager->getDefaultLanguage()->getId();
    $result = $this->mailManager->mail(
      'authentication_user_mapping',
      'pending_account_created',
      $recipient,
      $langcode,
      [
        'account_name' => $account->getDisplayName(),
        'review_url' => $review_url,
      ],
    );
    if (empty($result['result'])) {
      throw new \RuntimeException('Drupal could not send the pending-account notification.');
    }
  }

}
