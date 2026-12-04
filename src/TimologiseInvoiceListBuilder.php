<?php

declare(strict_types=1);

namespace Drupal\timologise;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Url;
use Drupal\timologise\Entity\TimologiseInvoice;

/**
 * Orders' documents, those needing attention and those still waiting first.
 *
 * A shop that has been failing to invoice for a week must learn on day one,
 * and a list that buries three failures under two hundred successes is a list
 * nobody reads.
 */
class TimologiseInvoiceListBuilder extends EntityListBuilder {

  /**
   * {@inheritdoc}
   */
  protected function getEntityIds(): array {
    return $this->getStorage()->getQuery()
      ->accessCheck(TRUE)
      ->sort('needs_attention', 'DESC')
      ->sort('next_attempt', 'DESC')
      ->sort('changed', 'DESC')
      ->pager(50)
      ->execute();
  }

  /**
   * {@inheritdoc}
   *
   * @return array
   *   The table header.
   */
  public function buildHeader(): array {
    return [
      'order' => $this->t('Order'),
      'type' => $this->t('Document'),
      'state' => $this->t('State'),
      'number' => $this->t('Number'),
      'mark' => $this->t('ΜΑΡΚ'),
      'attention' => $this->t('Needs attention'),
      'next' => $this->t('Next attempt'),
      'failure' => $this->t('Last failure'),
    ] + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   *
   * @return array
   *   One table row.
   */
  public function buildRow(EntityInterface $entity): array {
    assert($entity instanceof TimologiseInvoice);
    $next = $entity->get('next_attempt')->value;

    return [
      'order' => $entity->getOrderId(),
      'type' => $entity->getDocumentType() ?: '—',
      'state' => $entity->getState(),
      'number' => $entity->getNumber() ?? '—',
      'mark' => $entity->getMark() ?? '—',
      'attention' => $entity->needsAttention() ? $this->t('Yes') : '',
      'next' => $next ? date('Y-m-d H:i', (int) $next) : '',
      // Verbatim: it is the only description of the problem anybody gets.
      'failure' => $entity->getFailure() ?? '',
    ] + parent::buildRow($entity);
  }

  /**
   * {@inheritdoc}
   *
   * @return array
   *   The operations.
   */
  public function getDefaultOperations(EntityInterface $entity, ?CacheableMetadata $cacheability = NULL): array {
    $operations = parent::getDefaultOperations($entity, $cacheability);

    if ($entity instanceof TimologiseInvoice && (!$entity->isIssued() || !$entity->hasDetails())) {
      $operations['retry'] = [
        'title' => $this->t('Retry'),
        'url' => Url::fromRoute('timologise.document_retry', ['timologise_invoice' => $entity->id()]),
        'weight' => 0,
      ];
    }

    return $operations;
  }

  /**
   * {@inheritdoc}
   *
   * @return array
   *   The render array.
   */
  public function render(): array {
    $build = parent::render();
    $build['table']['#empty'] = $this->t('No documents yet.');

    return $build;
  }

}
