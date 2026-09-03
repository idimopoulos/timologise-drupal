<?php

declare(strict_types=1);

namespace Drupal\Tests\timologise\Functional;

use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\Tests\BrowserTestBase;

/**
 * Setting goods or services on a product variation type.
 *
 * A browser test because the thing worth proving is that the control appears on
 * a form somebody actually visits and that submitting it persists — neither of
 * which a kernel test can see.
 *
 * @group timologise
 */
class VariationTypeNatureFormTest extends BrowserTestBase {

  /**
   * The theme to install for the test.
   *
   * @var string
   */
  protected $defaultTheme = 'stark';

  /**
   * Modules to install for the test.
   *
   * @var string[]
   */
  protected static $modules = [
    'commerce', 'commerce_price', 'commerce_store', 'commerce_product',
    'commerce_order', 'commerce_tax', 'key', 'timologise',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->drupalLogin($this->drupalCreateUser([
      'administer commerce_product_type',
    ]));
  }

  /**
   * The control appears, defaults to goods, and saves what is chosen.
   */
  public function testNatureCanBeSetOnVariationType(): void {
    $this->drupalGet('admin/commerce/config/product-variation-types/default/edit');
    $this->assertSession()->statusCodeEquals(200);

    // Goods by default, so a shop that never touches it sells goods.
    $this->assertSession()->fieldValueEquals('nature', 'goods');

    $this->submitForm(['nature' => 'services'], 'Save');

    $type = ProductVariationType::load('default');
    $this->assertSame('services', $type->getThirdPartySetting('timologise', 'nature'));
  }

}
