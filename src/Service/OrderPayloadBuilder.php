<?php

declare(strict_types=1);

namespace Drupal\timologise\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\profile\Entity\ProfileInterface;
use Drupal\timologise\Entity\TimologiseInstance;
use Drupal\timologise\Exception\UnmappedTaxRate;

/**
 * Turns a Commerce order into the draft the API expects.
 *
 * Money is taken from Commerce's own totals, already rounded, and never
 * recomputed here. Two systems arriving at cents independently is how a
 * document gets refused over a single cent, and the one that would be wrong is
 * the one that did the arithmetic twice.
 */
class OrderPayloadBuilder {

  /**
   * The category for a line that carries no VAT.
   */
  public const NO_VAT = 7;

  public function __construct(protected ProductClassifier $classifier) {}

  /**
   * The draft payload for an order.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   * @param \Drupal\timologise\Entity\TimologiseInstance $instance
   *   The business issuing it.
   * @param int $seriesId
   *   The series to issue under, which carries the document type.
   *
   * @return array
   *   The payload.
   */
  public function build(OrderInterface $order, TimologiseInstance $instance, int $seriesId): array {
    $payload = [
      'series_id' => $seriesId,
      // The order's own date, not today: a document queued overnight belongs
      // to the day the sale happened.
      'issue_date' => date('Y-m-d', (int) $order->getPlacedTime() ?: time()),
      'buyer_reference' => $order->getOrderNumber() ?: NULL,
      'lines' => [],
    ];

    foreach ($order->getItems() as $index => $item) {
      $payload['lines'][] = $this->line($item, $instance, $index + 1);
    }

    return $payload;
  }

  /**
   * The counterparty an order should be billed to, if it names one.
   *
   * Retail documents carry none at all, so this is only consulted for the
   * types that require one.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   *
   * @return array|null
   *   The customer payload, or NULL for a retail sale.
   */
  public function customer(OrderInterface $order): ?array {
    $profile = $order->getBillingProfile();

    if (!$profile instanceof ProfileInterface || !$profile->hasField('tax_number')) {
      return NULL;
    }

    $vat = $profile->get('tax_number')->value;

    if (!is_string($vat) || trim($vat) === '') {
      return NULL;
    }

    $address = $profile->hasField('address') ? $profile->get('address')->first() : NULL;

    return array_filter([
      'name' => $address?->get('organization')->getValue()
        ?: trim(($address?->get('given_name')->getValue() ?? '') . ' ' . ($address?->get('family_name')->getValue() ?? '')),
      'vat_number' => trim($vat),
      'country' => $address?->get('country_code')->getValue() ?: 'GR',
      'address_street' => $address?->get('address_line1')->getValue(),
      'address_city' => $address?->get('locality')->getValue(),
      'address_postal_code' => $address?->get('postal_code')->getValue(),
    ], static fn ($value): bool => $value !== NULL && $value !== '');
  }

  /**
   * One order item as a document line.
   *
   * @param \Drupal\commerce_order\Entity\OrderItemInterface $item
   *   The order item.
   * @param \Drupal\timologise\Entity\TimologiseInstance $instance
   *   The business issuing it.
   * @param int $number
   *   The line number, from one.
   *
   * @return array
   *   The line payload.
   */
  protected function line(OrderItemInterface $item, TimologiseInstance $instance, int $number): array {
    $classifications = $instance->getClassifications();
    $isGoods = $this->classifier->isGoods($item);

    return [
      'line_number' => $number,
      'description' => $item->getTitle(),
      'quantity' => $item->getQuantity(),
      'measurement_unit' => 1,
      'unit_price' => $item->getUnitPrice()?->getNumber() ?? '0',
      'vat_category' => $this->vatCategory($item, $instance),
      // Goods and services are distinguished per line, which is what lets one
      // document carry both — the sales types admit service lines, and only
      // the service types are restrictive.
      'income_classification_category' => $isGoods ? 'category1_1' : 'category1_3',
      'income_classification_type' => $classifications['type'] ?? NULL,
    ];
  }

  /**
   * The myDATA VAT category for an order item.
   *
   * @param \Drupal\commerce_order\Entity\OrderItemInterface $item
   *   The order item.
   * @param \Drupal\timologise\Entity\TimologiseInstance $instance
   *   The business issuing it.
   *
   * @return int
   *   The myDATA VAT category.
   */
  protected function vatCategory(OrderItemInterface $item, TimologiseInstance $instance): int {
    $map = $instance->getVatCategories();
    $adjustments = $item->getAdjustments(['tax']);

    foreach ($adjustments as $adjustment) {
      $rate = (string) $adjustment->getSourceId();

      if (isset($map[$rate])) {
        return (int) $map[$rate];
      }
    }

    // A line carrying no tax at all is category 7, "άνευ ΦΠΑ 0%". That is a
    // statement rather than an absence: an intra-community supply is exempt,
    // and saying so is what the document is for.
    if ($adjustments === []) {
      return self::NO_VAT;
    }

    // A rate the merchant has not mapped must never be guessed. Guessing wrong
    // produces a VAT return that is wrong, on a document that cannot be
    // corrected — only credited. Stopping the order is the cheaper failure.
    throw new UnmappedTaxRate(sprintf(
      'No myDATA VAT category is mapped for tax rate [%s]. Map it before this order can be issued.',
      (string) $adjustments[0]->getSourceId(),
    ));
  }

}
