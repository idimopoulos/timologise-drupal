<?php

declare(strict_types=1);

namespace Drupal\timologise\Plugin\QueueWorker;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\timologise\Entity\TimologiseInvoice;
use Drupal\timologise\Service\OrderDocuments;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Takes one document one run further, off the request.
 *
 * Queued because AADE is somebody else's server, occasionally slow and
 * occasionally down: an order must never fail to complete because a tax
 * authority was unreachable. The run itself is OrderDocuments::process(),
 * which records the answer and schedules the next run on the record; cron
 * queues it again when it is due.
 *
 * @QueueWorker(
 *   id = "timologise_issue",
 *   title = @Translation("Issue a myDATA document"),
 *   cron = {"time" = 60}
 * )
 */
class IssueOrderDocument extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs the worker.
   *
   * @param array $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin id.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\timologise\Service\OrderDocuments $documents
   *   Runs the protocol.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Loads the record.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected OrderDocuments $documents,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('timologise.order_documents'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    $record = $this->entityTypeManager->getStorage('timologise_invoice')
      ->load($data['record_id'] ?? 0);

    if (!$record instanceof TimologiseInvoice) {
      // Deleted between queueing and processing. Nothing to do, and raising
      // would loop.
      return;
    }

    // Never thrown back at the queue: the answer, whatever it is, is on the
    // record with its next attempt, and cron queues it again when that is due.
    // A released item would run beside the one cron queues.
    $record->set('queued', FALSE);
    $this->documents->process($record);
  }

}
