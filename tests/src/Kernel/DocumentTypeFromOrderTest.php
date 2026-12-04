<?php

declare(strict_types=1);

namespace Drupal\Tests\timologise\Kernel;

use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderItem;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\Tests\commerce_order\Kernel\OrderKernelTestBase;
use Drupal\profile\Entity\Profile;
use Drupal\timologise\DocumentType\DocumentTypeRuleInterface;
use TimologiseOnline\Document\DocumentType;

/**
 * Reading the goods-aware resolution off a real order.
 *
 * The rule itself is the library's (DocumentTypeResolver), tested there as a
 * table. This
 * asks the other half: that the three facts are pulled off a Commerce order
 * correctly — the ΑΦΜ from the billing profile's tax_number, the country from
 * its address rather than the shipping one, and goods from the variation type.
 *
 * @group timologise
 */
class DocumentTypeFromOrderTest extends OrderKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // The base imports USD; a Greek shop bills in euro.
    $this->container->get('commerce_price.currency_importer')->import('EUR');

    // commerce_tax ships field.field.profile.customer.tax_number, which is
    // where the buyer's ΑΦΜ lives. Without its config installed the field does
    // not exist and every order looks like a retail sale.
    $this->installConfig(['commerce_tax']);
  }

  /**
   * Modules to install for the test.
   *
   * @var string[]
   */
  protected static $modules = ['commerce_tax', 'key', 'timologise'];

  /**
   * A variation type selling either goods or services.
   *
   * @param string $id
   *   The machine name.
   * @param string $nature
   *   Either goods or services.
   */
  protected function variationType(string $id, string $nature): ProductVariationType {
    $type = ProductVariationType::create([
      'id' => $id,
      'label' => ucfirst($id),
      'orderItemType' => 'default',
    ]);
    $type->setThirdPartySetting('timologise', 'nature', $nature);
    $type->save();

    return $type;
  }

  /**
   * An order billed to the given country, with the given ΑΦΜ.
   *
   * @param string|null $vatNumber
   *   The buyer's ΑΦΜ, or NULL for a consumer.
   * @param string $country
   *   Where they are billed.
   * @param string[] $variationTypes
   *   One variation type id per line.
   */
  protected function order(?string $vatNumber, string $country, array $variationTypes): Order {
    $values = ['type' => 'customer', 'address' => ['country_code' => $country]];

    if ($vatNumber !== NULL) {
      // The field records which scheme the number belongs to as well as the
      // number itself, so that "verified against VIES" can mean something.
      $values['tax_number'] = [
        'type' => $country === 'GR' ? 'other' : 'european_union_vat',
        'value' => $vatNumber,
      ];
    }

    $profile = Profile::create($values);
    $profile->save();

    $order = Order::create(['type' => 'default', 'store_id' => 1, 'billing_profile' => $profile]);
    $order->save();

    foreach ($variationTypes as $index => $bundle) {
      $variation = ProductVariation::create([
        'type' => $bundle,
        'sku' => $bundle . '-' . $index,
        'title' => $bundle,
        'price' => new Price('100', 'EUR'),
      ]);
      $variation->save();

      $item = OrderItem::create([
        'type' => 'default',
        'purchased_entity' => $variation,
        'quantity' => 1,
        'unit_price' => new Price('100', 'EUR'),
      ]);
      $item->save();
      $order->addItem($item);
    }

    $order->save();

    return $order;
  }

  /**
   * The resolver, as the container builds it.
   */
  protected function resolve(Order $order): string {
    return $this->container->get('timologise.document_type.goods_aware')->typeFor($order);
  }

  /**
   * A ΑΦΜ on the billing profile makes it an invoice.
   */
  public function testBusinessOrderResolvesToInvoice(): void {
    $this->variationType('physical', 'goods');

    $this->assertSame(
      DocumentType::SALES_INVOICE,
      $this->resolve($this->order('094123456', 'GR', ['physical'])),
    );
  }

  /**
   * No ΑΦΜ is a retail sale, and carries no counterparty.
   */
  public function testConsumerOrderResolvesToRetailReceipt(): void {
    $this->variationType('physical', 'goods');

    $this->assertSame(
      DocumentType::RETAIL_RECEIPT,
      $this->resolve($this->order(NULL, 'GR', ['physical'])),
    );
  }

  /**
   * The variation type decides goods or services.
   */
  public function testServicesOnlyOrderResolvesToServiceInvoice(): void {
    $this->variationType('download', 'services');

    $this->assertSame(
      DocumentType::SERVICE_INVOICE,
      $this->resolve($this->order('094123456', 'GR', ['download'])),
    );
  }

  /**
   * The case that settled the design: one document, goods family.
   */
  public function testMixedOrderResolvesToTheGoodsFamilyType(): void {
    $this->variationType('physical', 'goods');
    $this->variationType('download', 'services');

    $this->assertSame(
      DocumentType::SALES_INVOICE,
      $this->resolve($this->order('094123456', 'GR', ['download', 'physical'])),
      'A sales invoice admits service lines; a service invoice would reject the goods.',
    );
  }

  /**
   * Unconfigured variation types are goods, so a shop that never sets it works.
   */
  public function testVariationTypeWithoutSettingIsGoods(): void {
    ProductVariationType::create([
      'id' => 'plain',
      'label' => 'Plain',
      'orderItemType' => 'default',
    ])->save();

    $this->assertSame(
      DocumentType::SALES_INVOICE,
      $this->resolve($this->order('094123456', 'GR', ['plain'])),
    );
  }

  /**
   * A variation may override what its type says.
   *
   * The escape hatch for one service among a shop's goods, which should not
   * need a whole variation type of its own.
   */
  public function testVariationOverridesItsTypesNature(): void {
    $this->variationType('physical', 'goods');

    $profile = Profile::create([
      'type' => 'customer',
      'address' => ['country_code' => 'GR'],
      'tax_number' => ['type' => 'other', 'value' => '094123456'],
    ]);
    $profile->save();

    $variation = ProductVariation::create([
      'type' => 'physical',
      'sku' => 'consultancy',
      'title' => 'Consultancy',
      'price' => new Price('100', 'EUR'),
      // A service sold under a goods type.
      'timologise_nature' => 'services',
    ]);
    $variation->save();

    $item = OrderItem::create([
      'type' => 'default',
      'purchased_entity' => $variation,
      'quantity' => 1,
      'unit_price' => new Price('100', 'EUR'),
    ]);
    $item->save();

    $order = Order::create(['type' => 'default', 'store_id' => 1, 'billing_profile' => $profile]);
    $order->save();
    $order->addItem($item);
    $order->save();

    $this->assertSame(
      DocumentType::SERVICE_INVOICE,
      $this->resolve($order),
      'The variation says services even though its type says goods.',
    );
  }

  /**
   * An empty override falls through to the type.
   */
  public function testEmptyOverrideFollowsTheType(): void {
    $this->variationType('download', 'services');

    $order = $this->order('094123456', 'GR', ['download']);

    $this->assertSame(DocumentType::SERVICE_INVOICE, $this->resolve($order));
  }

  /**
   * Billed abroad is an intra-community supply.
   */
  public function testEuBusinessResolvesToIntraCommunitySupply(): void {
    $this->variationType('physical', 'goods');

    $this->assertSame(
      DocumentType::SALES_INTRA_COMMUNITY,
      $this->resolve($this->order('DE123456789', 'DE', ['physical'])),
    );
  }

  /**
   * An order with no billing profile still produces a document.
   */
  public function testOrderWithoutBillingProfileFallsBackToRetailAtHome(): void {
    $this->variationType('physical', 'goods');

    $order = Order::create(['type' => 'default', 'store_id' => 1]);
    $order->save();

    $this->assertSame(DocumentType::RETAIL_RECEIPT, $this->resolve($order));
  }

  /**
   * The order data key overrides the ΑΦΜ either way.
   */
  public function testInvoiceRequestedOnTheOrder(): void {
    $this->variationType('physical', 'goods');
    $this->variationType('download', 'services');

    $abroad = $this->order(NULL, 'US', ['physical']);
    $this->assertSame(DocumentType::RETAIL_RECEIPT, $this->resolve($abroad), 'Unset: the ΑΦΜ decides.');
    $abroad->setData(DocumentTypeRuleInterface::INVOICE_REQUESTED, TRUE);
    $this->assertSame(DocumentType::SALES_THIRD_COUNTRY, $this->resolve($abroad));

    $services = $this->order(NULL, 'CH', ['download']);
    $services->setData(DocumentTypeRuleInterface::INVOICE_REQUESTED, TRUE);
    $this->assertSame(DocumentType::SERVICE_THIRD_COUNTRY, $this->resolve($services));

    $business = $this->order('094123456', 'GR', ['physical']);
    $business->setData(DocumentTypeRuleInterface::INVOICE_REQUESTED, FALSE);
    $this->assertSame(DocumentType::RETAIL_RECEIPT, $this->resolve($business));
  }

}
