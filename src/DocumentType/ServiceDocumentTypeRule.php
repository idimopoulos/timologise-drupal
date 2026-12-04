<?php

declare(strict_types=1);

namespace Drupal\timologise\DocumentType;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\profile\Entity\ProfileInterface;
use TimologiseOnline\Document\DocumentType;
use TimologiseOnline\Document\EuVatTerritory;

/**
 * Services only: a retail receipt, or an invoice by where the buyer is billed.
 *
 * | Buyer asked for | Billed in   | Document |
 * | --------------- | ----------- | -------- |
 * | a receipt       | anywhere    | 11.2     |
 * | an invoice      | Greece      | 2.1      |
 * | an invoice      | another EU  | 2.2      |
 * | an invoice      | elsewhere   | 2.3      |
 *
 * journal9's rule before the cutover (AadeApiHelper::computeInvoiceType), the
 * one the minimum cutover keeps. What "asked for an invoice" means is the
 * site's: the order data key DocumentTypeRuleInterface::INVOICE_REQUESTED when
 * the site sets it, else a ΑΦΜ on the billing profile's tax_number. journal9
 * reads its own field instead, by overriding wantsInvoice() or replacing the
 * service.
 */
class ServiceDocumentTypeRule implements DocumentTypeRuleInterface {

  /**
   * {@inheritdoc}
   */
  public function typeFor(OrderInterface $order): string {
    $profile = $order->getBillingProfile();

    if (!$this->wantsInvoice($order, $profile)) {
      return DocumentType::RETAIL_SERVICE_RECEIPT;
    }

    $country = $this->countryOf($profile);

    if (EuVatTerritory::isDomestic($country)) {
      return DocumentType::SERVICE_INVOICE;
    }

    return EuVatTerritory::contains($country)
      ? DocumentType::SERVICE_INTRA_COMMUNITY
      : DocumentType::SERVICE_THIRD_COUNTRY;
  }

  /**
   * Whether the buyer asked for an invoice rather than a receipt.
   */
  protected function wantsInvoice(OrderInterface $order, ?ProfileInterface $profile): bool {
    $requested = $order->getData(self::INVOICE_REQUESTED);

    if (is_bool($requested)) {
      return $requested;
    }

    if ($profile === NULL || !$profile->hasField('tax_number')) {
      return FALSE;
    }

    $vat = $profile->get('tax_number')->value;

    return is_string($vat) && trim($vat) !== '';
  }

  /**
   * The billing country; Greece when the profile names none.
   */
  protected function countryOf(?ProfileInterface $profile): string {
    if ($profile === NULL || !$profile->hasField('address') || $profile->get('address')->isEmpty()) {
      return 'GR';
    }

    $country = $profile->get('address')->first()?->get('country_code')->getValue();

    return is_string($country) && $country !== '' ? strtoupper($country) : 'GR';
  }

}
