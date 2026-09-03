<?php

declare(strict_types=1);

namespace Drupal\timologise\Service;

/**
 * Whether a country is inside the EU VAT territory.
 *
 * Deliberately not commerce_tax's european_union_vat plugin country list. That
 * list answers a different question — "does this look like an EU VAT number" —
 * and so includes the Isle of Man, which uses GB VAT and is a third country
 * since Brexit, and Monaco, which uses FR VAT. Reusing it would report a sale
 * to the Isle of Man as an intra-community supply.
 */
class EuVatTerritory {

  /**
   * The member states, by ISO 3166-1 alpha-2 code.
   *
   * Monaco is included because it is treated as France for VAT, which is the
   * question being asked here rather than which flag flies over it.
   */
  private const MEMBER_STATES = [
    'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI',
    'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MC',
    'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
  ];

  /**
   * Whether the country is in the EU VAT territory.
   *
   * @param string $countryCode
   *   An ISO 3166-1 alpha-2 code.
   *
   * @return bool
   *   TRUE when it is a member state.
   */
  public function contains(string $countryCode): bool {
    return in_array(strtoupper($countryCode), self::MEMBER_STATES, TRUE);
  }

  /**
   * Whether the country is Greece, where a sale is domestic.
   *
   * @param string $countryCode
   *   An ISO 3166-1 alpha-2 code.
   *
   * @return bool
   *   TRUE for Greece.
   */
  public function isDomestic(string $countryCode): bool {
    return strtoupper($countryCode) === 'GR';
  }

  /**
   * Whether the country is outside the EU VAT territory altogether.
   *
   * @param string $countryCode
   *   An ISO 3166-1 alpha-2 code.
   *
   * @return bool
   *   TRUE for a third country.
   */
  public function isThirdCountry(string $countryCode): bool {
    return !$this->contains($countryCode);
  }

}
