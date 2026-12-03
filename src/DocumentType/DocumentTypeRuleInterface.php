<?php

declare(strict_types=1);

namespace Drupal\timologise\DocumentType;

use Drupal\commerce_order\Entity\OrderInterface;

/**
 * Decides which myDATA document an order takes.
 *
 * A service (timologise.document_type) so a site can put its own rule in its
 * place. The default, ServiceDocumentTypeRule, is the rule journal9 issued by
 * before the cutover; GoodsAwareDocumentTypeRule is the library's full
 * resolver (goods or services, ΑΦΜ, country). The VAT table of COSMOS-1828
 * replaces both later.
 *
 * Asked once per order, when its record is created. Retries do not ask again,
 * so a document never changes type halfway through being issued.
 */
interface DocumentTypeRuleInterface {

  /**
   * The document type an order takes, e.g. "2.1".
   *
   * @throws \InvalidArgumentException
   *   When the order does not say enough to decide.
   */
  public function typeFor(OrderInterface $order): string;

}
