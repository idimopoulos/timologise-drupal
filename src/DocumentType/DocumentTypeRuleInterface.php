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
   * Order data key: the buyer asked for an invoice (TRUE) or a receipt (FALSE).
   *
   * A site that asks the buyer at checkout records the answer with
   * `$order->setData(DocumentTypeRuleInterface::INVOICE_REQUESTED, TRUE)`.
   * Unset, the rules fall back to whether the billing profile has a ΑΦΜ. With
   * TRUE and no ΑΦΜ, a buyer billed outside Greece and the EU gets a 1.3/2.3
   * that names them by name and country (TIM-122); in Greece or the EU the
   * instance refuses an invoice without one, so the site requires it at
   * checkout.
   */
  public const INVOICE_REQUESTED = 'timologise_invoice_requested';

  /**
   * The document type an order takes, e.g. "2.1".
   *
   * @throws \InvalidArgumentException
   *   When the order does not say enough to decide.
   */
  public function typeFor(OrderInterface $order): string;

}
