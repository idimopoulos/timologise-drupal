<?php

declare(strict_types=1);

namespace Drupal\Tests\timologise\Kernel;

use Drupal\timologise\Service\ClientFactory;
use Drupal\timologise\Entity\TimologiseInstance;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\timologise\DocumentType\DocumentTypeRuleInterface;
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\timologise\Entity\TimologiseInvoice;

/**
 * Journal9's minimum cutover: what goes on the document.
 *
 * The type rule (receipt 11.2; invoice 2.1, 2.2 or 2.3 by billing country),
 * the payment method by gateway (card 7, bank transfer 1), VAT and income
 * classification per type, and the credit note that cancels a document.
 *
 * @group timologise
 */
class CutoverRulesTest extends TimologiseKernelTestBase {

  /**
   * Modules to install for the test.
   *
   * @var string[]
   */
  protected static $modules = [
    'commerce_tax',
    'key',
    'timologise',
    'commerce_payment',
    'commerce_payment_example',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('commerce_payment');
    $this->installEntitySchema('commerce_payment_method');
    $this->installConfig('commerce_payment');

    // As journal9 has them.
    PaymentGateway::create([
      'id' => 'bank_transfer',
      'label' => 'Bank transfer',
      'plugin' => 'manual',
    ])->save();
    PaymentGateway::create([
      'id' => 'alphabank_payment',
      'label' => 'Alpha Bank',
      'plugin' => 'example_offsite_redirect',
      'configuration' => ['redirect_method' => 'post', 'payment_method_types' => ['credit_card']],
    ])->save();
  }

  /**
   * Issues an order's document to the end.
   */
  protected function issue(?string $vatNumber, string $country = 'GR', ?string $gateway = NULL): TimologiseInvoice {
    $record = $this->documents()->issueFor($this->order($vatNumber, $country, $gateway));
    $this->assertNotNull($record);
    $this->step($record);

    return $this->reload($record);
  }

  /**
   * Receipt, or invoice by country: the rule journal9 issues by today.
   */
  public function testDocumentTypeRule(): void {
    $expected = [
      '11.2' => [NULL, 'GR', 'E3_561_003'],
      '2.1' => ['EL094014201', 'GR', 'E3_561_001'],
      '2.2' => ['DE123456789', 'DE', 'E3_561_005'],
      '2.3' => ['12-3456789', 'US', 'E3_561_006'],
    ];

    foreach ($expected as $type => [$vat, $country, $classification]) {
      $record = $this->issue($vat, $country);
      $this->assertTrue($record->isIssued(), "$type issued: " . $record->getFailure());
      $this->assertSame((string) $type, $record->getDocumentType());

      $document = $this->remote($record);
      $this->assertSame((string) $type, $document['invoice_type']);
      $this->assertSame(1, $document['lines'][0]['vat_category'], "$type at 24%");
      $this->assertSame($classification, $document['lines'][0]['income_classification_type']);
      $this->assertSame('category1_3', $document['lines'][0]['income_classification_category']);
    }

    // The counterparty is named with its VAT number, without the prefix.
    $customers = array_column($this->fake->customers(), 'vat_number', 'country');
    $this->assertSame('094014201', $customers['GR']);
    $this->assertSame('123456789', $customers['DE']);
    $this->assertSame('123456789', $customers['US']);
  }

  /**
   * The type rule is a service a site replaces.
   */
  public function testDocumentTypeRuleIsSwappable(): void {
    $this->container->set('timologise.document_type', new class() implements DocumentTypeRuleInterface {

      /**
       * {@inheritdoc}
       */
      public function typeFor(OrderInterface $order): string {
        return '2.1';
      }

    });
    // Built after the swap, as a site's container would build it.
    $this->container->set('timologise.order_documents', NULL);

    $record = $this->documents()->issueFor($this->order(NULL));
    $this->assertSame('2.1', $record?->getDocumentType());
  }

  /**
   * Payment method by gateway: card 7, bank transfer 1, a mapping overrides.
   */
  public function testPaymentMethodByGateway(): void {
    $card = $this->issue(NULL, 'GR', 'alphabank_payment');
    $bank = $this->issue(NULL, 'GR', 'bank_transfer');
    $none = $this->issue(NULL, 'GR');

    $this->assertSame(7, $card->getPaymentMethod());
    $this->assertSame(7, $this->remote($card)['payment_method']);
    $this->assertSame(1, $bank->getPaymentMethod());
    $this->assertSame(1, $this->remote($bank)['payment_method']);
    // No gateway and no default: none sent, and the API says cash.
    $this->assertNull($none->getPaymentMethod());
    $this->assertSame(3, $this->remote($none)['payment_method']);

    $this->instance->setPaymentMethods(['bank_transfer' => 6])->set('default_payment_method', 5)->save();
    $this->assertSame(6, $this->issue(NULL, 'GR', 'bank_transfer')->getPaymentMethod());
    $this->assertSame(5, $this->issue(NULL, 'GR')->getPaymentMethod());
  }

  /**
   * Zero VAT for 2.2 is configuration only, and needs an exemption.
   */
  public function testZeroRateNeedsAnExemption(): void {
    $this->instance->setDocumentSettings([
      '2.2' => [
        'vat_category' => 7,
        'income_classification_type' => 'E3_561_005',
        'income_classification_category' => 'category1_3',
      ],
    ])->save();

    $record = $this->issue('DE123456789', 'DE');
    $this->assertSame(TimologiseInvoice::FAILED, $record->getState());
    $this->assertTrue($record->needsAttention());
    $this->assertStringContainsString('needs an exemption category', (string) $record->getFailure());
    $this->assertSame([], $this->fake->documents(), 'Nothing was drafted.');

    $this->instance->setDocumentSettings([
      '2.2' => [
        'vat_category' => 7,
        'vat_exemption_category' => 14,
        'income_classification_type' => 'E3_561_005',
        'income_classification_category' => 'category1_3',
      ],
    ])->save();

    $record = $this->issue('DE123456789', 'DE');
    $this->assertTrue($record->isIssued(), (string) $record->getFailure());
    $line = $this->remote($record)['lines'][0];
    $this->assertSame(7, $line['vat_category']);
    $this->assertSame(14, $line['vat_exemption_category']);
    // Nothing of what the customer paid is VAT on this document.
    $this->assertEquals(150.0, $line['unit_price']);
    $this->assertSame('150.00', $this->remote($record)['total_value']);
  }

  /**
   * The settings are checked both ways, as the instance checks them.
   */
  public function testDocumentSettingsProblems(): void {
    $problems = static fn (array $settings): array => TimologiseInstance::documentSettingsProblems('2.2', $settings);

    $this->assertSame([], $problems(['vat_category' => 1]));
    $this->assertSame([], $problems(['vat_category' => 7, 'vat_exemption_category' => 14]));
    $this->assertCount(1, $problems(['vat_category' => 7]));
    $this->assertCount(1, $problems(['vat_category' => 1, 'vat_exemption_category' => 14]));
    $this->assertCount(1, $problems(['vat_category' => 8]));
    $this->assertCount(1, $problems(['vat_category' => 7, 'vat_exemption_category' => 40]));
    $this->assertCount(1, $problems(['vat_category' => 1, 'income_classification_type' => 'X']));
  }

  /**
   * A credit note cancels the whole document and carries its classification.
   */
  public function testCreditNoteCancelsTheWholeDocument(): void {
    $order = $this->order('EL094014201', 'GR', 'bank_transfer');

    // Nothing issued yet: nothing to credit.
    $this->assertNull($this->documents()->creditFor($order));

    $original = $this->documents()->issueFor($order);
    $this->step($original);
    $original = $this->reload($original);
    $this->assertTrue($original->isIssued());

    $credit = $this->documents()->creditFor($order);
    $this->assertNotNull($credit);
    $this->assertTrue($credit->isCreditNote());
    $this->assertSame('5.1', $credit->getDocumentType());
    $this->assertSame($credit->id(), $this->documents()->creditFor($order)?->id(), 'Asked again: the same credit note.');

    $this->step($credit);
    $credit = $this->reload($credit);
    $this->assertTrue($credit->isIssued(), (string) $credit->getFailure());
    $this->assertNotNull($credit->getMark());
    $this->assertSame(1, $credit->getPaymentMethod());

    $document = $this->remote($credit);
    $this->assertSame('5.1', $document['invoice_type']);
    $this->assertSame($original->getDraftId(), $document['correlated_invoice_id']);
    $this->assertSame('drupal:acme:credit-' . $order->id(), $document['external_reference']);
    $this->assertSame('E3_561_001', $document['lines'][0]['income_classification_type']);
    $this->assertSame('150.00', $document['total_value']);
    $this->assertSame($credit->id(), $this->documents()->creditNoteOf($order)?->id());
    $this->assertSame($original->id(), $this->documents()->invoiceOf($order)?->id());
  }

  /**
   * The client reaches the instance through Drupal's Guzzle, with the key.
   */
  public function testClientFactoryUsesTheKey(): void {
    $this->container->get('entity_type.manager')->getStorage('key')->create([
      'id' => 'token',
      'label' => 'Token',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => 'secret'],
    ])->save();

    $factory = new ClientFactory(
      $this->container->get('http_client_factory'),
      $this->container->get('key.repository'),
    );
    // Built without complaint: the key holds a token.
    $factory->forInstance($this->instance);
    $this->addToAssertionCount(1);

    $this->instance->set('key', 'missing');
    $this->expectExceptionMessage('No API key is configured');
    $factory->forInstance($this->instance);
  }

  /**
   * A site that asks the buyer says so on the order (TIM-122).
   *
   * An invoice to a buyer outside Greece and the EU without a VAT number is a
   * 2.3 naming them by name and country, and its credit note a 5.1. A receipt
   * asked for is a receipt even with a ΑΦΜ on the profile.
   */
  public function testInvoiceRequestedOnTheOrder(): void {
    $abroad = $this->order(NULL, 'US', 'bank_transfer');
    $abroad->setData(DocumentTypeRuleInterface::INVOICE_REQUESTED, TRUE)->save();
    $record = $this->documents()->issueFor($abroad);
    $this->assertSame('2.3', $record?->getDocumentType());
    $this->step($record);
    $record = $this->reload($record);
    $this->assertTrue($record->isIssued(), (string) $record->getFailure());

    $customers = array_column($this->fake->customers(), 'vat_number', 'country');
    $this->assertArrayHasKey('US', $customers);
    $this->assertNull($customers['US'], 'Named by name and country alone.');

    $credit = $this->documents()->creditFor($abroad);
    $this->assertSame('5.1', $credit?->getDocumentType());
    $this->step($credit);
    $this->assertTrue($this->reload($credit)->isIssued(), (string) $this->reload($credit)->getFailure());

    $receipt = $this->order('EL094014201', 'GR');
    $receipt->setData(DocumentTypeRuleInterface::INVOICE_REQUESTED, FALSE)->save();
    $this->assertSame('11.2', $this->documents()->issueFor($receipt)?->getDocumentType());
  }

}
