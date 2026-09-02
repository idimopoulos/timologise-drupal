<?php

declare(strict_types=1);

namespace Drupal\timologise;

use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Entity\EntityInterface;

/**
 * Lists the configured businesses.
 */
class TimologiseInstanceListBuilder extends ConfigEntityListBuilder {

  /**
   * {@inheritdoc}
   *
   * @return array
   *   The table header.
   */
  public function buildHeader(): array {
    return [
      'label' => $this->t('Business'),
      'base_url' => $this->t('Instance'),
      'stores' => $this->t('Stores'),
      'series' => $this->t('Types mapped'),
    ] + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   *
   * @return array
   *   One table row.
   */
  public function buildRow(EntityInterface $entity): array {
    /** @var \Drupal\timologise\Entity\TimologiseInstance $entity */
    return [
      'label' => $entity->label(),
      'base_url' => $entity->getBaseUrl(),
      'stores' => count($entity->getStoreUuids()),
      // A business mapping no types issues nothing, which is worth seeing at a
      // glance rather than discovering when the first order goes uninvoiced.
      'series' => count($entity->getSeriesMap()) ?: $this->t('none'),
    ] + parent::buildRow($entity);
  }

}
