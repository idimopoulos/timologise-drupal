<?php

declare(strict_types=1);

namespace Drupal\timologise\Event;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Component\EventDispatcher\Event;
use Drupal\timologise\Entity\TimologiseInvoice;

/**
 * A document of an order was issued, or stopped for a person.
 *
 * For the site: whatever shows or mails the fiscal number waits for ISSUED,
 * because the number exists only once timologise.online has issued the
 * document. The record carries the number, ΜΑΡΚ, QR URL and links.
 */
final class DocumentEvent extends Event {

  /**
   * AADE accepted the document; its number and ΜΑΡΚ are on the record.
   */
  public const ISSUED = 'timologise.document_issued';

  /**
   * The document needs a person: refused, misconfigured, or retried too long.
   */
  public const NEEDS_ATTENTION = 'timologise.document_needs_attention';

  public function __construct(
    private readonly TimologiseInvoice $record,
    private readonly ?OrderInterface $order,
  ) {}

  /**
   * The record: getNumber(), getMark(), getQrUrl(), getShareUrl()...
   */
  public function getRecord(): TimologiseInvoice {
    return $this->record;
  }

  /**
   * The order it belongs to.
   */
  public function getOrder(): ?OrderInterface {
    return $this->order;
  }

}
