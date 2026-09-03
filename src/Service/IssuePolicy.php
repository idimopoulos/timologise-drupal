<?php

declare(strict_types=1);

namespace Drupal\timologise\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * When an order's document should be issued.
 *
 * A property of how the customer paid, not of the business. Bank transfer and
 * cash on delivery leave a real order the moment checkout completes — the
 * supply happens and the document is owed then, whatever the bank does later.
 * A card or PayPal order is not an order at all until the money clears, and
 * invoicing one that fails would put a document at AADE for a sale that never
 * happened, correctable only by a credit note.
 *
 * So the choice belongs on the payment gateway. The business setting is the
 * default a new gateway inherits.
 */
class IssuePolicy {

  /**
   * Issue when checkout completes.
   */
  public const ON_PLACE = 'place';

  /**
   * Issue once a payment for the order has completed.
   */
  public const ON_PAYMENT = 'payment';

  public function __construct(protected EntityTypeManagerInterface $entityTypeManager) {}

  /**
   * When this order's document is owed.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   * @param string $default
   *   What the business says, for a gateway that expresses no preference.
   *
   * @return string
   *   Either ON_PLACE or ON_PAYMENT.
   */
  public function forOrder(OrderInterface $order, string $default = self::ON_PLACE): string {
    return $this->forGateway($this->gatewayOf($order), $default);
  }

  /**
   * When a gateway's documents are owed.
   *
   * Kept apart from reading the gateway off an order so the decision can be
   * tested as a decision, without reproducing the field magic that finds it.
   *
   * @param object|null $gateway
   *   The payment gateway, or NULL when the order names none.
   * @param string $default
   *   What the business says, for a gateway that expresses no preference.
   *
   * @return string
   *   Either ON_PLACE or ON_PAYMENT.
   */
  public function forGateway(?object $gateway, string $default = self::ON_PLACE): string {
    if ($gateway === NULL || !method_exists($gateway, 'getThirdPartySetting')) {
      // No gateway names itself on the order — an offline arrangement, or a
      // free order. Checkout completion is the only moment there is.
      return self::ON_PLACE;
    }

    $setting = $gateway->getThirdPartySetting('timologise', 'issue_on', $default);

    // Anything unrecognised issues at checkout rather than never. A setting
    // nobody understands must not mean "issue nothing", which is how a shop
    // finds out a month later that it has invoiced none of its sales.
    return $setting === self::ON_PAYMENT ? self::ON_PAYMENT : self::ON_PLACE;
  }

  /**
   * The payment gateway an order was checked out with.
   *
   * Read through the generic entity API so commerce_payment stays an optional
   * presence rather than a dependency: a shop taking payment elsewhere still
   * invoices, and this simply finds nothing.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   *
   * @return object|null
   *   The gateway, or NULL when the order names none.
   */
  protected function gatewayOf(OrderInterface $order): ?object {
    if (!$order->hasField('payment_gateway')) {
      return NULL;
    }

    $gateway = $order->get('payment_gateway')->entity;

    return is_object($gateway) && method_exists($gateway, 'getThirdPartySetting') ? $gateway : NULL;
  }

}
