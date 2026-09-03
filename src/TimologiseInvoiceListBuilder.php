<?php

declare(strict_types=1);

namespace Drupal\timologise;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\timologise\Entity\TimologiseInvoice;

/**
 * Lists the documents issued, and the ones that could not be.
 *
 * Ordered worst first. A shop that has been failing to invoice for a week must
 * learn on day one, and a list that buries three failures under two hundred
 * successes is a list nobody reads.
 */
class TimologiseInvoiceListBuilder extends EntityListBuilder {

  /**
   * {@inheritdoc}
   */
  protected function getEntityIds(): array {
    return $this->getStorage()->getQuery()
      ->accessCheck(TRUE)
      ->sort('state')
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
      'mark' => $this->t('ΜΑΡΚ'),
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

    return [
      'order' => $entity->getOrderId(),
      'type' => $entity->get('document_type')->value ?: '—',
      'state' => $entity->getState(),
      'mark' => $entity->getMark() ?? '—',
      // Verbatim: it is the only description of the problem anybody gets.
      'failure' => $entity->get('failure')->value ?: '',
    ] + parent::buildRow($entity);
  }

}
