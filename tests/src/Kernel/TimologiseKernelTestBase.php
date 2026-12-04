<?php

declare(strict_types=1);

namespace Drupal\Tests\timologise\Kernel;

use Drupal\commerce_order\Adjustment;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderItem;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\Core\Http\ClientFactory as HttpClientFactory;
use Drupal\Tests\commerce_order\Kernel\OrderKernelTestBase;
use Drupal\key\KeyRepositoryInterface;
use Drupal\profile\Entity\Profile;
use Drupal\timologise\Entity\TimologiseInstance;
use Drupal\timologise\Entity\TimologiseInvoice;
use Drupal\timologise\Service\ClientFactory;
use Drupal\timologise\Service\OrderDocuments;
use GuzzleHttp\Psr7\HttpFactory;
use TimologiseOnline\Client\TimologiseClient;
use TimologiseOnline\Issue\Outcome;
use TimologiseOnline\Testing\FakeApi;

/**
 * A Commerce site issuing through the library's FakeApi.
 *
 * The fake is the PSR-18 face of the same fake the library holds to the
 * API's openapi.json, so these tests meet the API's answers, not a mock's.
 */
abstract class TimologiseKernelTestBase extends OrderKernelTestBase {

  /**
   * Modules to install for the test.
   *
   * @var string[]
   */
  protected static $modules = ['commerce_tax', 'key', 'timologise'];

  /**
   * The fake instance.
   */
  protected FakeApi $fake;

  /**
   * The business orders are issued through.
   */
  protected TimologiseInstance $instance;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->container->get('commerce_price.currency_importer')->import('EUR');
    $this->installEntitySchema('timologise_invoice');
    $this->installConfig(['commerce_tax']);

    ProductVariationType::create([
      'id' => 'fee',
      'label' => 'Fee',
      'orderItemType' => 'default',
    ])->save();

    $this->fake = new FakeApi();
    $this->fake->reset();

    $this->instance = TimologiseInstance::create([
      'id' => 'acme',
      'label' => 'Acme',
      'status' => TRUE,
      'base_url' => 'https://fake.timologise.online',
      'key' => 'token',
      'stores' => [$this->store->uuid()],
      'auto_issue' => FALSE,
    ]);
    $map = [];

    foreach (['11.2', '2.1', '2.2', '2.3', '5.1', '11.4'] as $type) {
      $map[$type] = $this->fake->seriesFor($type);
    }

    $this->instance->setSeriesMap($map)->save();

    $fake = $this->fake;
    $factory = new class(
      $this->container->get('http_client_factory'),
      $this->container->get('key.repository'),
      $fake,
    ) extends ClientFactory {

      public function __construct(HttpClientFactory $http, KeyRepositoryInterface $keys, private FakeApi $fake) {
        parent::__construct($http, $keys);
      }

      /**
       * {@inheritdoc}
       */
      public function forInstance(TimologiseInstance $instance): TimologiseClient {
        $psr17 = new HttpFactory();

        return new TimologiseClient($instance->getBaseUrl(), FakeApi::TOKEN, $this->fake->psr18($psr17, $psr17), $psr17, $psr17);
      }

    };
    $this->container->set('timologise.client_factory', $factory);
  }

  /**
   * The service under test.
   */
  protected function documents(): OrderDocuments {
    return $this->container->get('timologise.order_documents');
  }

  /**
   * A completed order for a €150 fee, 24% VAT included (€29.03).
   *
   * @param string|null $vatNumber
   *   The buyer's ΑΦΜ: an invoice when given, a receipt when NULL.
   * @param string $country
   *   Where they are billed.
   * @param string|null $gateway
   *   The payment gateway id.
   */
  protected function order(?string $vatNumber = NULL, string $country = 'GR', ?string $gateway = NULL): Order {
    $values = [
      'type' => 'customer',
      'address' => [
        'country_code' => $country,
        'organization' => 'Πανεπιστήμιο Αιγαίου',
        'address_line1' => 'Λόφος Πανεπιστημίου',
        'locality' => 'Μυτιλήνη',
        'postal_code' => '81100',
      ],
    ];

    if ($vatNumber !== NULL) {
      $values['tax_number'] = ['type' => 'other', 'value' => $vatNumber];
    }

    $profile = Profile::create($values);
    $profile->save();

    $variation = ProductVariation::create([
      'type' => 'fee',
      'sku' => 'apc-' . $this->randomMachineName(),
      'title' => 'Publication fee',
      'price' => new Price('150', 'EUR'),
    ]);
    $variation->save();

    $item = OrderItem::create([
      'type' => 'default',
      'purchased_entity' => $variation,
      'title' => 'Publication fee',
      'quantity' => 1,
      'unit_price' => new Price('150', 'EUR'),
    ]);
    $item->addAdjustment(new Adjustment([
      'type' => 'tax',
      'label' => 'VAT',
      'amount' => new Price('29.03', 'EUR'),
      'percentage' => '0.24',
      'source_id' => 'standard_vat|default|24',
      'included' => TRUE,
      'locked' => TRUE,
    ]));
    $item->save();

    $values = [
      'type' => 'default',
      'state' => 'completed',
      'store_id' => $this->store->id(),
      'billing_profile' => $profile,
      'mail' => 'author@example.gr',
      'order_items' => [$item],
    ];

    if ($gateway !== NULL) {
      $values['payment_gateway'] = $gateway;
    }

    $order = Order::create($values);
    $order->save();

    return $order;
  }

  /**
   * One run, as the queue worker makes it, on a freshly loaded record.
   */
  protected function step(TimologiseInvoice $record): ?Outcome {
    $fresh = $this->reload($record);
    $fresh->set('queued', FALSE);

    return $this->documents()->process($fresh);
  }

  /**
   * The record as stored.
   */
  protected function reload(TimologiseInvoice $record): TimologiseInvoice {
    $storage = $this->container->get('entity_type.manager')->getStorage('timologise_invoice');
    $storage->resetCache([$record->id()]);
    $fresh = $storage->load($record->id());
    $this->assertInstanceOf(TimologiseInvoice::class, $fresh);

    return $fresh;
  }

  /**
   * The document at the fake behind a record.
   *
   * @return array
   *   The document as the fake keeps it.
   */
  protected function remote(TimologiseInvoice $record): array {
    $id = $this->reload($record)->getDraftId();
    $this->assertNotNull($id, 'The record holds a draft id.');
    $document = $this->fake->document($id);
    $this->assertNotNull($document);

    return $document;
  }

}
