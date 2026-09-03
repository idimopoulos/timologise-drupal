<?php

declare(strict_types=1);

namespace Drupal\timologise\Exception;

/**
 * A Commerce tax rate nobody has mapped to a myDATA VAT category.
 *
 * Terminal by construction: no amount of retrying maps a rate. The fix is a
 * setting, and the message says so — which is the difference between an order
 * somebody can rescue and one that sits failing every hour until a person
 * happens to look.
 */
class UnmappedTaxRate extends TimologiseException {

  /**
   * Constructs the exception.
   *
   * @param string $message
   *   Which rate is unmapped, and what to do about it.
   */
  public function __construct(string $message) {
    parent::__construct($message, 'unmapped_tax_rate', 0);
  }

}
