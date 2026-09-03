<?php

declare(strict_types=1);

namespace Drupal\Tests\timologise\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\timologise\Service\VatCategories;

/**
 * Suggesting a VAT category from a percentage.
 *
 * Only ever a suggestion: it preselects what the merchant then confirms. A
 * guess accepted silently would be a wrong VAT return on a document that can
 * only be credited, never corrected.
 *
 * @group timologise
 *
 * @coversDefaultClass \Drupal\timologise\Service\VatCategories
 */
class VatCategoriesTest extends UnitTestCase {

  /**
   * The Greek rates and the categories AADE reads them as.
   *
   * @return array
   *   Each case a percentage and the expected category.
   */
  public static function rateProvider(): array {
    return [
      'standard 24%' => ['0.24', 1],
      'reduced 13%' => ['0.13', 2],
      'super-reduced 6%' => ['0.06', 3],
      'island 17%' => ['0.17', 4],
      'island 9%' => ['0.09', 5],
      'island 4%' => ['0.04', 6],
      'zero' => ['0', 7],
    ];
  }

  /**
   * @covers ::forPercentage
   *
   * @dataProvider rateProvider
   */
  public function testPercentagesSuggestTheirCategory(string $percentage, int $expected): void {
    $this->assertSame($expected, VatCategories::forPercentage($percentage));
  }

  /**
   * A rate Greece does not levy has no category to suggest.
   *
   * @covers ::forPercentage
   */
  public function testUnknownRateSuggestsNothing(): void {
    $this->assertNull(VatCategories::forPercentage('0.21'));
    $this->assertNull(VatCategories::forPercentage('0.075'));
  }

  /**
   * Rounding must not merge rates that share a whole number.
   *
   * @covers ::forPercentage
   */
  public function testCloseRatesAreNotConfused(): void {
    $this->assertSame(6, VatCategories::forPercentage('0.04'));
    $this->assertSame(9, VatCategories::forPercentage('0.03'));
    $this->assertNotSame(
      VatCategories::forPercentage('0.04'),
      VatCategories::forPercentage('0.03'),
    );
  }

  /**
   * Every suggestion must be a category the form can offer.
   *
   * @covers ::all
   */
  public function testEverySuggestionIsOfferedByTheForm(): void {
    $offered = array_keys(VatCategories::all());

    foreach (self::rateProvider() as $case) {
      $this->assertContains($case[1], $offered);
    }
  }

}
