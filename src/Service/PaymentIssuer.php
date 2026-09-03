<?php

declare(strict_types=1);

namespace Drupal\timologise\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Queue\QueueFactory;

/**
 * Issues an order's document once its payment has completed.
 *
 * The other half of the placement subscriber. An order paid by card is not an
 * order until the money clears, so nothing is owed at checkout completion —
 * and issuing one that then fails would put a document at AADE for a sale that
 * never happened, withdrawable only by a credit note.
 */
class PaymentIssuer {

  public function __construct(
    protected OrderIssuer $issuer,
    protected InstanceRepository $instances,
    protected IssuePolicy $policy,
    protected QueueFactory $queueFactory,
  ) {}

  /**
   * Queues the order's document, if it was waiting for this.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order the payment was against.
   */
  public function onPaymentCompleted(OrderInterface $order): void {
    $store = $order->getStore();
    $instance = $store === NULL ? NULL : $this->instances->forStore($store);

    if ($instance === NULL) {
      return;
    }

    // An order whose gateway issues at checkout has already been queued. A
    // second payment against it — a top-up, a retry after a decline — must not
    // queue it again.
    if ($this->policy->forOrder($order, $instance->getIssueOn()) !== IssuePolicy::ON_PAYMENT) {
      return;
    }

    $record = $this->issuer->recordFor($order);

    if ($record === NULL || $record->isIssued()) {
      return;
    }

    $this->queueFactory->get('timologise_issue')->createItem([
      'record_id' => $record->id(),
    ]);
  }

}
