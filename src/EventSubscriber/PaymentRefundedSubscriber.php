<?php

declare(strict_types=1);

namespace Drupal\timologise\EventSubscriber;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\state_machine\Event\WorkflowTransitionEvent;
use Drupal\timologise\Service\CreditNoteIssuer;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Credits an order when a payment against it is refunded.
 *
 * Written without naming a commerce_payment class anywhere, so the module does
 * not depend on the payment module being installed. A shop that takes payment
 * elsewhere still invoices; this listener simply never fires.
 */
class PaymentRefundedSubscriber implements EventSubscriberInterface {

  public function __construct(protected CreditNoteIssuer $creditNotes) {}

  /**
   * {@inheritdoc}
   *
   * @return array
   *   The subscribed events.
   */
  public static function getSubscribedEvents(): array {
    return [
      'commerce_payment.refund.post_transition' => ['onRefund'],
      'commerce_payment.partially_refund.post_transition' => ['onRefund'],
    ];
  }

  /**
   * Issues a credit note for what was given back.
   *
   * @param \Drupal\state_machine\Event\WorkflowTransitionEvent $event
   *   The transition.
   */
  public function onRefund(WorkflowTransitionEvent $event): void {
    $payment = $event->getEntity();

    // Checked by type id rather than by class, which is what keeps
    // commerce_payment an optional presence rather than a dependency.
    if ($payment->getEntityTypeId() !== 'commerce_payment') {
      return;
    }

    // Read through the generic entity API rather than the payment interface,
    // which keeps commerce_payment an optional presence rather than a
    // dependency.
    $order = $payment->get('order_id')->entity;

    if (!$order instanceof OrderInterface) {
      return;
    }

    $amount = $payment->get('refunded_amount')->number;

    if (!is_string($amount) && !is_numeric($amount)) {
      return;
    }

    $this->creditNotes->credit($order, (string) $amount);
  }

}
