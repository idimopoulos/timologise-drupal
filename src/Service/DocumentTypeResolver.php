<?php

declare(strict_types=1);

namespace Drupal\timologise\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\profile\Entity\ProfileInterface;

/**
 * Decides which myDATA document an order requires.
 *
 * Three things decide it, and the order already knows two:
 *
 * - whether the buyer gave a ΑΦΜ, which is the switch between an invoice and a
 *   retail receipt;
 * - where the buyer is billed, against the EU VAT territory;
 * - whether anything in the order is goods rather than services.
 *
 * One document per order, whatever it contains. That is not a simplification:
 * AADE's own rules let a sales type carry service lines and only the service
 * types are restrictive, so a mixed order takes the goods-family type because
 * that is the one that admits both. The goods-versus-services distinction still
 * reaches the books through each line's classification category.
 *
 * The rule is kept separate from reading it off an order so the table can be
 * tested as a table, without building a Commerce order for each row.
 */
class DocumentTypeResolver {

  public function __construct(
    protected EuVatTerritory $territory,
    protected ProductClassifier $classifier,
  ) {}

  /**
   * The document an order requires.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   *
   * @return string
   *   A myDATA document type.
   */
  public function forOrder(OrderInterface $order): string {
    $profile = $order->getBillingProfile();

    return $this->resolve(
      $this->vatNumberOf($profile),
      $this->countryOf($profile),
      $this->classifier->orderContainsGoods($order),
    );
  }

  /**
   * The document these facts require.
   *
   * @param string|null $vatNumber
   *   The buyer's ΑΦΜ, or NULL when they gave none.
   * @param string $countryCode
   *   Where the buyer is billed.
   * @param bool $containsGoods
   *   Whether anything in the order is goods.
   *
   * @return string
   *   A myDATA document type.
   */
  public function resolve(?string $vatNumber, string $countryCode, bool $containsGoods): string {
    // No ΑΦΜ is a retail sale, wherever the buyer is. Retail documents identify
    // no counterparty at all, which is what the type means — a placeholder ΑΦΜ
    // would be refused, and would put a consumer's identity in AADE's records
    // for no benefit.
    if ($vatNumber === NULL || trim($vatNumber) === '') {
      return $containsGoods
        ? DocumentType::RETAIL_RECEIPT
        : DocumentType::RETAIL_SERVICE_RECEIPT;
    }

    if ($this->territory->isDomestic($countryCode)) {
      return $containsGoods
        ? DocumentType::SALES_INVOICE
        : DocumentType::SERVICE_INVOICE;
    }

    if ($this->territory->contains($countryCode)) {
      return $containsGoods
        ? DocumentType::SALES_INTRA_COMMUNITY
        : DocumentType::SERVICE_INTRA_COMMUNITY;
    }

    return $containsGoods
      ? DocumentType::SALES_THIRD_COUNTRY
      : DocumentType::SERVICE_THIRD_COUNTRY;
  }

  /**
   * The ΑΦΜ on a billing profile, if it carries one.
   *
   * Read from Commerce's own tax_number field rather than a field of our own:
   * it already validates EU VAT numbers and can verify them against VIES, and
   * a second field would mean two places for a customer's ΑΦΜ to disagree.
   *
   * @param \Drupal\profile\Entity\ProfileInterface|null $profile
   *   The billing profile, or NULL for an order that has none yet.
   *
   * @return string|null
   *   The ΑΦΜ, or NULL when none was given.
   */
  protected function vatNumberOf(?ProfileInterface $profile): ?string {
    if ($profile === NULL || !$profile->hasField('tax_number')) {
      return NULL;
    }

    $value = $profile->get('tax_number')->value;

    return is_string($value) && trim($value) !== '' ? $value : NULL;
  }

  /**
   * Where the buyer is billed.
   *
   * The billing address, never the shipping one: VAT follows who is billed, and
   * a Greek business having goods delivered to Bulgaria is still a domestic
   * sale.
   *
   * @param \Drupal\profile\Entity\ProfileInterface|null $profile
   *   The billing profile, or NULL for an order that has none yet.
   *
   * @return string
   *   An ISO 3166-1 alpha-2 code, defaulting to Greece.
   */
  protected function countryOf(?ProfileInterface $profile): string {
    if ($profile === NULL || !$profile->hasField('address')) {
      // A shop with no billing address collected is selling at home; that is
      // also the only assumption that produces a document rather than an error.
      return 'GR';
    }

    $country = $profile->get('address')->country_code;

    return is_string($country) && $country !== '' ? $country : 'GR';
  }

}
