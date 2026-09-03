<?php

declare(strict_types=1);

namespace Drupal\timologise\Service;

/**
 * The myDATA VAT categories a line can carry.
 *
 * Named here rather than pulled from the API so the settings form can be built
 * without reaching across the network to draw a dropdown. They change when
 * Greek law changes, which is seldom and never quietly.
 */
final class VatCategories {

  /**
   * Category => the rate it stands for.
   *
   * The percentages are how a merchant recognises them; the numbers are what
   * AADE reads. Both are shown, because the person mapping these knows their
   * shop's rates and not AADE's numbering.
   *
   * @return array
   *   Category number => label.
   */
  public static function all(): array {
    return [
      1 => '24%',
      2 => '13%',
      3 => '6%',
      4 => '17%',
      5 => '9%',
      6 => '4%',
      9 => '3%',
      10 => '4% (αρ.31 ν.5057/2023)',
      7 => '0% — άνευ ΦΠΑ',
      8 => 'Χωρίς ΦΠΑ — εγγραφές εκτός πεδίου',
    ];
  }

  /**
   * The category a percentage most likely means.
   *
   * Used only to preselect a mapping the merchant then confirms. A guess that
   * is silently accepted would be a wrong VAT return; a guess that is shown and
   * saved deliberately is a shortcut.
   *
   * @param string $percentage
   *   A Commerce tax rate percentage, as a decimal string like "0.24".
   *
   * @return int|null
   *   The category, or NULL when nothing matches closely.
   */
  public static function forPercentage(string $percentage): ?int {
    $asPercent = (float) $percentage * 100;

    // A list of pairs rather than a map: array keys cannot be floats, and
    // rounding a rate to an integer key would make 3% and 4% collide with the
    // reduced categories that share their whole number.
    $known = [[24.0, 1], [13.0, 2], [6.0, 3], [17.0, 4], [9.0, 5], [4.0, 6], [3.0, 9], [0.0, 7]];

    foreach ($known as [$rate, $category]) {
      if (abs($asPercent - $rate) < 0.01) {
        return $category;
      }
    }

    return NULL;
  }

}
