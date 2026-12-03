<?php

declare(strict_types=1);

namespace Drupal\timologise\Series;

use Drupal\timologise\Entity\TimologiseInstance;

/**
 * Which timologise series a document is issued under.
 *
 * A service (timologise.series_resolver) so the site can answer from its own
 * data: journal9 keeps a series per journal/conference and gateway on its
 * payment settings. The default reads the business's series rows.
 *
 * The module never names a fiscal number: it names a series, and
 * timologise.online numbers the document in it when it is issued.
 */
interface SeriesResolverInterface {

  /**
   * The series id at the API, or NULL when none is mapped.
   *
   * @param \Drupal\timologise\Entity\TimologiseInstance $instance
   *   The business issuing it.
   * @param string $documentType
   *   The myDATA type, e.g. "2.1".
   * @param string $group
   *   What the site passed to issueFor() as the series group (a journal, a
   *   conference), '' for none.
   * @param string $gateway
   *   The payment gateway id, '' for none.
   */
  public function seriesFor(TimologiseInstance $instance, string $documentType, string $group, string $gateway): ?int;

}
