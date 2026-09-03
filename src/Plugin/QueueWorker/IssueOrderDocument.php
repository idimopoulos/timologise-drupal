<?php

declare(strict_types=1);

namespace Drupal\timologise\Plugin\QueueWorker;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\timologise\Entity\TimologiseInvoice;
use Drupal\timologise\Exception\TimologiseException;
use Drupal\timologise\Service\OrderIssuer;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Issues a document for an order, off the request.
 *
 * Queued because AADE is somebody else's server, occasionally slow and
 * occasionally down. A customer who has paid must not be watching a spinner
 * while we find that out, and an order must never fail to complete because a
 * tax authority was unreachable.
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
   * @param \Drupal\timologise\Service\OrderIssuer $issuer
   *   Issues the document.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Loads the record.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected OrderIssuer $issuer,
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
      $container->get('timologise.order_issuer'),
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
      // The record was deleted between queueing and processing. Nothing to do,
      // and re-queueing would loop.
      return;
    }

    try {
      $this->issuer->advance($record);
    }
    catch (TimologiseException $e) {
      // Retryable: the instance is unreachable, or the document is still
      // transmitting. Suspending leaves the item on the queue and stops the
      // rest of the run, because everything behind it is going to the same
      // unreachable place.
      throw new SuspendQueueException($e->getMessage(), 0, $e);
    }
  }

}
