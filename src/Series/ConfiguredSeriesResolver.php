<?php

declare(strict_types=1);

namespace Drupal\timologise\Series;

use Drupal\timologise\Entity\TimologiseInstance;

/**
 * The series rows on the business: the most specific row wins.
 *
 * Rows may name a group and a gateway (deployed as configuration); the
 * settings form edits the rows for a type alone.
 */
class ConfiguredSeriesResolver implements SeriesResolverInterface {

  /**
   * {@inheritdoc}
   */
  public function seriesFor(TimologiseInstance $instance, string $documentType, string $group, string $gateway): ?int {
    return $instance->seriesFor($documentType, $group, $gateway);
  }

}
