<?php

declare(strict_types=1);

namespace Drupal\timologise\Service;

use Drupal\commerce_order\Adjustment;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_price\Calculator;
use Drupal\commerce_price\Price;
use Drupal\profile\Entity\ProfileInterface;
use Drupal\timologise\Entity\TimologiseInstance;
use Drupal\timologise\Entity\TimologiseInvoice;
use Drupal\timologise\Exception\UnmappedTaxRate;
use TimologiseOnline\Client\ErrorCode;
use TimologiseOnline\Client\TimologiseException;
use TimologiseOnline\Tax\VatCategories;

/**
 * Turns a Commerce order into the draft the API expects.
 *
 * Money comes from Commerce's own totals, already rounded, and is never
 * recomputed from percentages here: two systems arriving at cents
 * independently is how a document gets refused over one cent.
 *
 * A line is net of the tax Commerce charged on it, at the VAT category the
 * document type is configured with. When that category charges no VAT (an
 * exemption, say for 2.2/2.3 if the accountant decides so), the line is what
 * the customer paid: none of it is VAT on that document.
 *
 * A service, so a site with its own billing fields (journal9's business name)
 * can override customer() or the lines.
 */
class OrderPayloadBuilder {

  /**
   * The measurement unit of every line: pieces.
   */
  public const UNIT_PIECES = 1;

  /**
   * The instance's limits on a customer's address (StoreCustomerRequest).
   *
   * A value over one makes the instance refuse the whole document.
   */
  protected const MAX_STREET = 150;
  protected const MAX_POSTAL_CODE = 16;
  protected const MAX_CITY = 150;

  public function __construct(protected ProductClassifier $classifier) {}

  /**
   * The draft body for an order's document, without its customer_id.
   *
   * @throws \TimologiseOnline\Client\TimologiseException
   *   (not_configured) when the business's settings cannot produce a document
   *   the instance would accept: a person has to fix a setting.
   */
  public function build(OrderInterface $order, TimologiseInstance $instance, TimologiseInvoice $record, int $seriesId): array {
    $type = $record->getDocumentType();
    $settings = $instance->documentSettingsFor($type);
    $problems = TimologiseInstance::documentSettingsProblems($type, $settings);

    if ($problems !== []) {
      throw new TimologiseException(implode(' ', $problems), ErrorCode::NotConfigured->value);
    }

    $payload = [
      'series_id' => $seriesId,
      'external_reference' => (string) $record->get('external_reference')->value,
      'buyer_reference' => $order->getOrderNumber() ?: (string) $order->id(),
      'lines' => [],
    ];

    if ($record->getPaymentMethod() !== NULL) {
      $payload['payment_method'] = $record->getPaymentMethod();
    }

    foreach ($order->getItems() as $item) {
      $payload['lines'][] = $this->itemLine($item, $instance, $settings);
    }

    foreach ($order->getAdjustments() as $adjustment) {
      if ($adjustment->getType() !== 'tax') {
        $payload['lines'][] = $this->adjustmentLine($adjustment, $settings);
      }
    }

    if ($payload['lines'] === []) {
      throw new TimologiseException(sprintf('Order %s has nothing to invoice.', $order->id()), ErrorCode::NotConfigured->value);
    }

    return $payload;
  }

  /**
   * The counterparty, for a document type that names one.
   *
   * @return array
   *   A StoreApiCustomerRequest body.
   */
  public function customer(OrderInterface $order): array {
    $profile = $order->getBillingProfile();
    $address = $profile instanceof ProfileInterface && $profile->hasField('address') && !$profile->get('address')->isEmpty()
      ? $profile->get('address')->first()
      : NULL;
    $value = static fn (string $property): string => trim((string) ($address?->get($property)->getValue() ?? ''));

    $country = strtoupper($value('country_code') ?: 'GR');
    $name = $value('organization') ?: trim($value('given_name') . ' ' . $value('family_name')) ?: (string) $order->getEmail();

    $customer = [
      'name' => mb_substr($name, 0, 255),
      'country' => $country,
      'branch' => 0,
      'vat_number' => $this->vatNumberOf($profile, $country),
      // The second line is free text (building, department, premise), not
      // the street number: it follows the first line in the street. A
      // number, when there is one, is already part of the first line.
      // (Sent as the number it broke on anything over 32 characters.)
      'address_street' => $this->fit(implode(', ', array_filter([$value('address_line1'), $value('address_line2')])), static::MAX_STREET) ?: NULL,
      'address_postal_code' => $this->fit($value('postal_code'), static::MAX_POSTAL_CODE) ?: NULL,
      'address_city' => $this->fit($value('locality'), static::MAX_CITY) ?: NULL,
      'email' => $order->getEmail() ?: NULL,
    ];

    return array_filter($customer, static fn ($v): bool => $v !== NULL && $v !== '');
  }

  /**
   * A value cut to the instance's limit, at a word where one is near.
   */
  protected function fit(string $text, int $max): string {
    if (mb_strlen($text) <= $max) {
      return $text;
    }
    $cut = mb_substr($text, 0, $max);
    $space = mb_strrpos($cut, ' ');
    if ($space !== FALSE && $space >= intdiv($max * 3, 4)) {
      $cut = mb_substr($cut, 0, $space);
    }
    return rtrim($cut, " ,;-");
  }

  /**
   * The buyer's VAT number without its country prefix.
   */
  protected function vatNumberOf(?ProfileInterface $profile, string $country): ?string {
    if ($profile === NULL || !$profile->hasField('tax_number')) {
      return NULL;
    }

    $vat = strtoupper(preg_replace('/[\s.\-]/', '', (string) $profile->get('tax_number')->value) ?? '');

    if ($vat === '') {
      return NULL;
    }

    // "EL123456789" or "DE123456789": the country travels separately.
    foreach (array_unique([$country, $country === 'GR' ? 'EL' : $country]) as $prefix) {
      if (str_starts_with($vat, $prefix) && strlen($vat) > 2) {
        return substr($vat, 2);
      }
    }

    return $vat;
  }

  /**
   * One order item as a document line.
   */
  protected function itemLine(OrderItemInterface $item, TimologiseInstance $instance, array $settings): array {
    $category = $settings['vat_category'] ?? $this->mappedVatCategory($item, $instance);
    $exempt = VatCategories::rateOf($category) === 0.0;

    // What the customer paid for the line, after promotions, with its tax.
    $paid = $item->getAdjustedTotalPrice() ?? $item->getTotalPrice() ?? new Price('0', 'EUR');
    $tax = new Price('0', $paid->getCurrencyCode());

    foreach ($item->getAdjustments(['tax']) as $adjustment) {
      $tax = $tax->add($adjustment->getAmount());
    }

    $amount = $exempt ? $paid->getNumber() : $paid->subtract($tax)->getNumber();

    $line = $this->line(
      (string) $item->getTitle(),
      (string) $item->getQuantity(),
      $amount,
      $category,
      $settings,
    );

    // Goods and services are told apart per line when the type does not fix
    // the category, which is what lets one goods-family document carry both.
    $line['income_classification_category'] ??= $this->classifier->isGoods($item) ? 'category1_1' : 'category1_3';

    return $line;
  }

  /**
   * An order-level charge (shipping, a fee) as a line of its own.
   *
   * Dropped, the document would state less than the customer paid.
   */
  protected function adjustmentLine(Adjustment $adjustment, array $settings): array {
    if ($adjustment->isNegative()) {
      throw new TimologiseException(
        sprintf('The order has an order-level %s (%s), which a document cannot carry as a line. Apply it to the items.', $adjustment->getType(), $adjustment->getLabel()),
        ErrorCode::NotConfigured->value,
      );
    }

    $category = $settings['vat_category'] ?? 1;
    $line = $this->line((string) $adjustment->getLabel(), '1', $adjustment->getAmount()->getNumber(), $category, $settings);
    $line['income_classification_category'] ??= 'category1_3';

    return $line;
  }

  /**
   * A line from its parts.
   *
   * A quantity whose unit price would not come out in whole cents is sent as
   * one line of the whole amount, so the instance's arithmetic arrives at the
   * same total as Commerce's.
   */
  protected function line(string $description, string $quantity, string $amount, int $category, array $settings): array {
    $amount = Calculator::round($amount, 2);
    $unit = $amount;

    if (Calculator::compare($quantity, '1') !== 0) {
      $unit = Calculator::round(Calculator::divide($amount, $quantity), 2);

      if (Calculator::compare(Calculator::round(Calculator::multiply($unit, $quantity), 2), $amount) !== 0) {
        $description = sprintf('%s × %s', rtrim(rtrim($quantity, '0'), '.'), $description);
        $quantity = '1';
        $unit = $amount;
      }
    }

    $line = [
      'description' => mb_substr($description, 0, 255),
      'quantity' => (float) $quantity,
      'measurement_unit' => self::UNIT_PIECES,
      'unit_price' => (float) $unit,
      'vat_category' => $category,
      'income_classification_type' => $settings['income_classification_type'],
      'income_classification_category' => $settings['income_classification_category'],
    ];

    if ($settings['vat_exemption_category'] !== NULL) {
      $line['vat_exemption_category'] = $settings['vat_exemption_category'];
    }

    return array_filter($line, static fn ($v): bool => $v !== NULL);
  }

  /**
   * The VAT category the tax rate map gives an item.
   *
   * Only for a document type configured without a category. An untaxed line
   * is category 7, which needs an exemption the map cannot give, so it is
   * refused here rather than by the instance.
   */
  protected function mappedVatCategory(OrderItemInterface $item, TimologiseInstance $instance): int {
    $map = $instance->getVatCategories();
    $adjustments = $item->getAdjustments(['tax']);

    foreach ($adjustments as $adjustment) {
      $rate = (string) $adjustment->getSourceId();

      if (isset($map[$rate])) {
        return (int) $map[$rate];
      }
    }

    if ($adjustments === []) {
      throw new UnmappedTaxRate('The line carries no tax, so it needs a VAT category and an exemption category configured for its document type.');
    }

    // A rate the merchant has not mapped must never be guessed: a wrong VAT
    // category is a wrong return, on a document that can only be credited.
    throw new UnmappedTaxRate(sprintf(
      'No myDATA VAT category is mapped for tax rate [%s]. Map it before this order can be issued.',
      (string) $adjustments[0]->getSourceId(),
    ));
  }

}
