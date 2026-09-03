<?php

declare(strict_types=1);

namespace Drupal\timologise\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * The Commerce tax rates a shop actually charges.
 *
 * Read from the tax types the site has configured rather than from a fixed
 * list: a shop with a custom Greek tax type has rates nobody else has, and it
 * is those rates that arrive on an order item.
 */
class TaxRateRepository {

  public function __construct(protected EntityTypeManagerInterface $entityTypeManager) {}

  /**
   * Every rate the site can charge, keyed by the id an adjustment carries.
   *
   * @return array
   *   Rate id => a label naming the tax type, the zone and the percentage.
   */
  public function all(): array {
    $rates = [];

    foreach ($this->entityTypeManager->getStorage('commerce_tax_type')->loadMultiple() as $taxType) {
      $plugin = method_exists($taxType, 'getPlugin') ? $taxType->getPlugin() : NULL;

      if ($plugin === NULL || !method_exists($plugin, 'getZones')) {
        continue;
      }

      foreach ($plugin->getZones() as $zone) {
        foreach ($zone->getRates() as $rate) {
          // The id an adjustment reports is the tax type's id and the rate's,
          // joined — which is what has to be matched when a line is built.
          $rates[$taxType->id() . '|' . $rate->getId()] = sprintf(
            '%s — %s (%s)',
            $taxType->label(),
            $rate->getLabel(),
            $this->percentage($rate),
          );
        }
      }
    }

    return $rates;
  }

  /**
   * A rate's percentage, as a merchant would read it.
   *
   * @param object $rate
   *   A commerce_tax rate.
   *
   * @return string
   *   The percentage, for example "24%".
   */
  protected function percentage(object $rate): string {
    if (!method_exists($rate, 'getPercentage')) {
      return '';
    }

    $percentage = $rate->getPercentage();

    return $percentage === NULL
      ? ''
      : rtrim(rtrim(number_format((float) $percentage->getNumber() * 100, 2), '0'), '.') . '%';
  }

  /**
   * The raw percentage of a rate, for preselecting a category.
   *
   * @param string $rateId
   *   The rate id as {@see self::all()} keys it.
   *
   * @return string|null
   *   The percentage as a decimal string, or NULL when unknown.
   */
  public function percentageOf(string $rateId): ?string {
    [$taxTypeId, $id] = array_pad(explode('|', $rateId, 2), 2, '');

    $taxType = $this->entityTypeManager->getStorage('commerce_tax_type')->load($taxTypeId);
    $plugin = $taxType !== NULL && method_exists($taxType, 'getPlugin') ? $taxType->getPlugin() : NULL;

    if ($plugin === NULL || !method_exists($plugin, 'getZones')) {
      return NULL;
    }

    foreach ($plugin->getZones() as $zone) {
      foreach ($zone->getRates() as $rate) {
        if ($rate->getId() === $id && method_exists($rate, 'getPercentage')) {
          return $rate->getPercentage()?->getNumber();
        }
      }
    }

    return NULL;
  }

}
