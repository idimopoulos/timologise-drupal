<?php

declare(strict_types=1);

namespace Drupal\Tests\timologise\Kernel;

use Drupal\commerce_order\Adjustment;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderItem;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\commerce_store\Entity\Store;
use Drupal\profile\Entity\Profile;
use Drupal\Tests\commerce_order\Kernel\OrderKernelTestBase;
use Drupal\timologise\Client\TimologiseClient;
use Drupal\timologise\Entity\TimologiseInstance;
use Drupal\timologise\Entity\TimologiseInvoice;
use Drupal\timologise\Exception\TimologiseException;
use Drupal\timologise\Service\ClientFactory;
use Drupal\timologise\Service\DocumentType;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Issuing in two resumable steps.
 *
 * The behaviour worth proving is not that a document gets issued — it is that
 * issuing twice cannot produce two documents. Greek numbering is gapless by
 * law, so a second transmission spends a number nobody can reuse.
 *
 * @group timologise
 */
class OrderIssuerTest extends OrderKernelTestBase {

  /**
   * Modules to install for the test.
   *
   * @var string[]
   */
  protected static $modules = ['commerce_tax', 'key', 'timologise'];

  /**
   * The business orders are issued through.
   *
   * @var \Drupal\timologise\Entity\TimologiseInstance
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
      'id' => 'physical',
      'label' => 'Physical',
      'orderItemType' => 'default',
    ])->save();

    $this->instance = TimologiseInstance::create([
      'id' => 'acme',
      'label' => 'Acme',
      'status' => TRUE,
      'base_url' => 'http://timologise-api:8000',
      'key' => 'token',
      'stores' => [$this->store->uuid()],
      'issue_on' => 'place',
    ]);
    $this->instance->setSeriesMap([DocumentType::SALES_INVOICE => 7])->save();
  }

  /**
   * A mock client, wired in as the one the issuer will be handed.
   *
   * @return \PHPUnit\Framework\MockObject\MockObject
   *   The client.
   */
  protected function mockClient(): MockObject {
    $client = $this->createMock(TimologiseClient::class);

    $factory = $this->createMock(ClientFactory::class);
    $factory->method('forInstance')->willReturn($client);
    $this->container->set('timologise.client_factory', $factory);

    return $client;
  }

  /**
   * An order billed to a Greek business, with one goods line.
   */
  protected function order(): Order {
    $profile = Profile::create([
      'type' => 'customer',
      'address' => ['country_code' => 'GR'],
      'tax_number' => ['type' => 'other', 'value' => '094123456'],
    ]);
    $profile->save();

    $variation = ProductVariation::create([
      'type' => 'physical',
      'sku' => 'thing',
      'title' => 'Thing',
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

    $order = Order::create([
      'type' => 'default',
      'store_id' => $this->store->id(),
      'billing_profile' => $profile,
    ]);
    $order->save();
    $order->addItem($item);
    $order->save();

    return $order;
  }

  /**
   * A record is created against the order, in the resolved type.
   */
  public function testRecordIsCreatedForClaimedStore(): void {
    $record = $this->container->get('timologise.order_issuer')->recordFor($this->order());

    $this->assertInstanceOf(TimologiseInvoice::class, $record);
    $this->assertSame(TimologiseInvoice::PENDING, $record->getState());
    $this->assertSame(DocumentType::SALES_INVOICE, $record->get('document_type')->value);
  }

  /**
   * A store nobody claims is not an error, and issues nothing.
   */
  public function testStoreNoBusinessClaimsIssuesNothing(): void {
    $other = Store::create([
      'type' => 'online',
      'name' => 'Unclaimed',
      'mail' => 'x@example.gr',
      'address' => ['country_code' => 'GR'],
      'default_currency' => 'EUR',
    ]);
    $other->save();

    $order = Order::create(['type' => 'default', 'store_id' => $other->id()]);
    $order->save();

    $this->assertNull($this->container->get('timologise.order_issuer')->recordFor($order));
  }

  /**
   * The whole point: two attempts, one document.
   *
   * The client counts how many times it is asked to create a draft and to
   * issue. A second advance() must ask for neither, because the record already
   * carries a ΜΑΡΚ.
   */
  public function testAdvancingTwiceIssuesOneDocument(): void {
    $client = $this->mockClient();
    // The expectations are the assertions: exactly one draft, exactly one
    // transmission, however many times advance() is called.
    $client->expects($this->once())->method('createDraft')
      ->willReturn(['data' => ['id' => 42]]);
    $client->expects($this->once())->method('issue')
      ->willReturn(['data' => ['id' => 42, 'mark' => '400000000000001', 'number' => 'A-1']]);

    $issuer = $this->container->get('timologise.order_issuer');
    $record = $issuer->recordFor($this->order());

    $issuer->advance($record);
    $issuer->advance($record);

    $this->assertSame('400000000000001', $record->getMark());
    $this->assertTrue($record->isIssued());
  }

  /**
   * A worker that dies after drafting resumes at issuing.
   *
   * It must not create a second draft: the first one already holds a number's
   * worth of intent, and starting over would leave a spare draft behind.
   */
  public function testAdvancingResumesFromAnExistingDraft(): void {
    $client = $this->mockClient();
    // An existing draft must be reused: starting over would leave a spare
    // draft behind and lose the id that makes the retry safe.
    $client->expects($this->never())->method('createDraft');
    $client->expects($this->once())->method('issue')
      ->with(99)
      ->willReturn(['data' => ['mark' => '400000000000002']]);

    $issuer = $this->container->get('timologise.order_issuer');
    $record = $issuer->recordFor($this->order());
    // As if the worker had died here.
    $record->recordDraft(99)->save();

    $issuer->advance($record);

    $this->assertSame('400000000000002', $record->getMark());
  }

  /**
   * A retryable refusal is rethrown so the queue holds the item.
   */
  public function testRetryableFailureIsRethrownAndKeepsTheDraft(): void {
    $client = $this->mockClient();
    $client->method('createDraft')->willReturn(['data' => ['id' => 7]]);
    $client->method('issue')->willThrowException(
      new TimologiseException('Still transmitting.', 'issue_in_progress', 409),
    );

    $issuer = $this->container->get('timologise.order_issuer');
    $record = $issuer->recordFor($this->order());

    try {
      $issuer->advance($record);
      $this->fail('A retryable refusal should be rethrown.');
    }
    catch (TimologiseException $e) {
      $this->assertTrue($e->isRetryable());
    }

    // The draft survives, so the retry resumes rather than starting over.
    $this->assertSame(7, $record->getDraftId());
    $this->assertSame(TimologiseInvoice::DRAFTED, $record->getState());
    $this->assertStringContainsString('Still transmitting', (string) $record->get('failure')->value);
  }

  /**
   * A terminal refusal is recorded, not rethrown: retrying changes nothing.
   */
  public function testTerminalFailureIsRecordedRatherThanRetried(): void {
    $client = $this->mockClient();
    $client->method('createDraft')->willThrowException(
      new TimologiseException('The document cannot be issued as it stands.', 'not_issuable', 422),
    );
    $client->expects($this->never())->method('issue');

    $issuer = $this->container->get('timologise.order_issuer');
    $record = $issuer->recordFor($this->order());
    $issuer->advance($record);

    $this->assertSame(TimologiseInvoice::FAILED, $record->getState());
    $this->assertNull($record->getDraftId());
  }

  /**
   * A tax rate nobody mapped stops the order instead of being guessed at.
   *
   * A wrong VAT category is a wrong return, on a document that can only be
   * credited afterwards — so the cheaper failure is not issuing at all.
   */
  public function testUnmappedTaxRateStopsTheOrderBeforeAnythingIsSent(): void {
    $client = $this->mockClient();
    // Nothing may reach the API: the payload cannot be built.
    $client->expects($this->never())->method('createDraft');
    $client->expects($this->never())->method('issue');

    $order = $this->order();
    $item = $order->getItems()[0];
    $item->addAdjustment(new Adjustment([
      'type' => 'tax',
      'label' => 'VAT',
      'amount' => new Price('24', 'EUR'),
      'source_id' => 'gr_vat|standard',
    ]));
    $item->save();

    $issuer = $this->container->get('timologise.order_issuer');
    $record = $issuer->recordFor($order);
    $issuer->advance($record);

    $this->assertSame(TimologiseInvoice::FAILED, $record->getState());
    $this->assertNull($record->getDraftId(), 'Nothing may exist at the API.');
    $this->assertStringContainsString('gr_vat|standard', (string) $record->get('failure')->value);
    $this->assertStringContainsString('Map it', (string) $record->get('failure')->value);
  }

  /**
   * A mapped rate carries its category onto the line.
   */
  public function testMappedTaxRateBecomesItsVatCategory(): void {
    $this->instance->setVatCategories(['gr_vat|standard' => 1])->save();

    $order = $this->order();
    $item = $order->getItems()[0];
    $item->addAdjustment(new Adjustment([
      'type' => 'tax',
      'label' => 'VAT',
      'amount' => new Price('24', 'EUR'),
      'source_id' => 'gr_vat|standard',
    ]));
    $item->save();

    $payload = $this->container->get('timologise.payloads')->build($order, $this->instance, 7);

    $this->assertSame(1, $payload['lines'][0]['vat_category']);
  }

  /**
   * A line with no tax at all is 0%, which is a statement rather than a gap.
   */
  public function testLineWithNoTaxIsZeroRated(): void {
    $payload = $this->container->get('timologise.payloads')
      ->build($this->order(), $this->instance, 7);

    $this->assertSame(7, $payload['lines'][0]['vat_category']);
  }

  /**
   * A refund credits the document rather than correcting it.
   */
  public function testRefundIssuesCreditNoteAgainstTheOriginal(): void {
    $client = $this->mockClient();
    $client->method('createDraft')->willReturn(['data' => ['id' => 42]]);
    $client->method('issue')->willReturn(['data' => ['mark' => '400000000000001']]);

    $issuer = $this->container->get('timologise.order_issuer');
    $order = $this->order();
    $record = $issuer->recordFor($order);
    $issuer->advance($record);

    $this->instance->setSeriesMap([
      DocumentType::SALES_INVOICE => 7,
      DocumentType::CREDIT_NOTE => 8,
    ])->save();

    // The credit note must name the document it answers, or it is an
    // unrelated credit note (5.2), which says something different.
    $credit = $this->mockClient();
    $credit->expects($this->once())->method('createDraft')
      ->with($this->callback(fn (array $payload): bool => ($payload['correlated_invoice_id'] ?? NULL) === 42
        && $payload['series_id'] === 8))
      ->willReturn(['data' => ['id' => 43]]);
    $credit->method('issue')->willReturn(['data' => ['mark' => '400000000000009']]);

    $note = $this->container->get('timologise.credit_notes')->credit($order, '40.00');

    $this->assertNotNull($note);
    $this->assertSame(DocumentType::CREDIT_NOTE, $note->get('document_type')->value);
    $this->assertSame('400000000000009', $note->getMark());
  }

  /**
   * A retail receipt is credited by a retail credit note.
   */
  public function testRetailReceiptIsCreditedInKind(): void {
    $client = $this->mockClient();
    $client->method('createDraft')->willReturn(['data' => ['id' => 50]]);
    $client->method('issue')->willReturn(['data' => ['mark' => '400000000000010']]);

    $this->instance->setSeriesMap([
      DocumentType::RETAIL_RECEIPT => 9,
      DocumentType::RETAIL_CREDIT_NOTE => 10,
    ])->save();

    // No billing profile, so no ΑΦΜ: a retail sale.
    $variation = ProductVariation::create([
      'type' => 'physical',
      'sku' => 'retail-thing',
      'title' => 'Thing',
      'price' => new Price('50', 'EUR'),
    ]);
    $variation->save();

    $item = OrderItem::create([
      'type' => 'default',
      'purchased_entity' => $variation,
      'quantity' => 1,
      'unit_price' => new Price('50', 'EUR'),
    ]);
    $item->save();

    $order = Order::create(['type' => 'default', 'store_id' => $this->store->id()]);
    $order->save();
    $order->addItem($item);
    $order->save();

    $issuer = $this->container->get('timologise.order_issuer');
    $record = $issuer->recordFor($order);
    $issuer->advance($record);

    $this->assertSame(DocumentType::RETAIL_RECEIPT, $record->get('document_type')->value);

    $note = $this->container->get('timologise.credit_notes')->credit($order, '50.00');

    $this->assertNotNull($note);
    $this->assertSame(DocumentType::RETAIL_CREDIT_NOTE, $note->get('document_type')->value);
  }

  /**
   * Refunding before anything was issued credits nothing.
   *
   * That is a cancelled sale rather than a credited one.
   */
  public function testRefundWithNothingIssuedCreditsNothing(): void {
    $this->mockClient();

    $this->assertNull(
      $this->container->get('timologise.credit_notes')->credit($this->order(), '10.00'),
    );
  }

  /**
   * A type nobody mapped cannot be issued, and waiting will not map it.
   */
  public function testUnmappedDocumentTypeFailsPointingAtTheSetting(): void {
    $this->instance->setSeriesMap([])->save();
    $this->mockClient();

    $issuer = $this->container->get('timologise.order_issuer');
    $record = $issuer->recordFor($this->order());
    $issuer->advance($record);

    $this->assertSame(TimologiseInvoice::FAILED, $record->getState());
    $this->assertStringContainsString('No series is mapped', (string) $record->get('failure')->value);
  }

}
