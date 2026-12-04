<?php

declare(strict_types=1);

namespace Drupal\timologise\DocumentType;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\profile\Entity\ProfileInterface;
use Drupal\timologise\Service\ProductClassifier;
use TimologiseOnline\Document\DocumentTypeResolver;

/**
 * The library's full rule: ΑΦΜ, billing country, and goods or services.
 *
 * Available as timologise.document_type.goods_aware for a shop that sells
 * goods; the module's default is ServiceDocumentTypeRule. The table is the
 * library's (DocumentTypeResolver, tested there); this reads its three facts
 * off a Commerce order:
 *
 * - the ΑΦΜ from the billing profile's tax_number (Commerce's own field, which
 *   validates EU VAT numbers; a second field would be a second place for a
 *   customer's ΑΦΜ to disagree);
 * - the billing country, never the shipping one (VAT follows who is billed);
 * - whether any line is goods, from the variation type or its override.
 *
 * Whether the buyer asked for an invoice is a fourth, optional fact: the order
 * data key DocumentTypeRuleInterface::INVOICE_REQUESTED, when the site sets
 * it (see invoiceRequested()). Unset, the ΑΦΜ decides.
 */
class GoodsAwareDocumentTypeRule implements DocumentTypeRuleInterface {

  public function __construct(protected ProductClassifier $classifier) {}

  /**
   * {@inheritdoc}
   */
  public function typeFor(OrderInterface $order): string {
    $profile = $order->getBillingProfile();

    return (new DocumentTypeResolver())->resolve(
      $this->vatNumberOf($profile),
      $this->countryOf($profile),
      $this->classifier->orderContainsGoods($order),
      $this->invoiceRequested($order),
    );
  }

  /**
   * Whether the buyer asked for an invoice, or NULL when the site never said.
   *
   * Reads the order data key DocumentTypeRuleInterface::INVOICE_REQUESTED. A
   * site that keeps the answer elsewhere overrides this.
   */
  protected function invoiceRequested(OrderInterface $order): ?bool {
    $value = $order->getData(self::INVOICE_REQUESTED);

    return is_bool($value) ? $value : NULL;
  }

  /**
   * The ΑΦΜ on a billing profile, if it carries one.
   */
  protected function vatNumberOf(?ProfileInterface $profile): ?string {
    if ($profile === NULL || !$profile->hasField('tax_number')) {
      return NULL;
    }

    $value = $profile->get('tax_number')->value;

    return is_string($value) && trim($value) !== '' ? $value : NULL;
  }

  /**
   * Where the buyer is billed; Greece when no address was collected.
   */
  protected function countryOf(?ProfileInterface $profile): string {
    if ($profile === NULL || !$profile->hasField('address') || $profile->get('address')->isEmpty()) {
      return 'GR';
    }

    $country = $profile->get('address')->first()?->get('country_code')->getValue();

    return is_string($country) && $country !== '' ? $country : 'GR';
  }

}
