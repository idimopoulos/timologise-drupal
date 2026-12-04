<?php

declare(strict_types=1);

namespace Drupal\timologise\Exception;

use TimologiseOnline\Client\ErrorCode;
use TimologiseOnline\Client\TimologiseException;

/**
 * A Commerce tax rate nobody has mapped to a myDATA VAT category.
 *
 * Terminal by construction: no amount of retrying maps a rate. The fix is a
 * setting, so it carries not_configured, which the library treats as a
 * refusal on the business's side: the record is Failed and needs attention.
 */
class UnmappedTaxRate extends TimologiseException {

  /**
   * Constructs the exception.
   *
   * @param string $message
   *   Which rate is unmapped, and what to do about it.
   */
  public function __construct(string $message) {
    parent::__construct($message, ErrorCode::NotConfigured->value);
  }

}
