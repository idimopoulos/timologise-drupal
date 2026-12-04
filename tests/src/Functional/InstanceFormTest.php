<?php

declare(strict_types=1);

namespace Drupal\Tests\timologise\Functional;

use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\Tests\BrowserTestBase;
use Drupal\timologise\Entity\TimologiseInstance;
use Drupal\timologise\Entity\TimologiseInvoice;

/**
 * The settings form: payment methods, VAT per type, series from the instance.
 *
 * @group timologise
 */
class InstanceFormTest extends BrowserTestBase {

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
  protected static $modules = ['key', 'commerce_payment', 'timologise', 'timologise_mock_server'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->container->get('timologise_mock_server.server')->start('1|mock-token');
    $this->container->get('entity_type.manager')->getStorage('key')->create([
      'id' => 'token',
      'label' => 'Token',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => '1|mock-token'],
    ])->save();
    PaymentGateway::create(['id' => 'bank_transfer', 'label' => 'Bank transfer', 'plugin' => 'manual'])->save();

    TimologiseInstance::create([
      'id' => 'gnest',
      'label' => 'Global NEST',
      'base_url' => $this->baseUrl . '/timologise-mock',
      'key' => 'token',
    ])->save();

    $this->drupalLogin($this->drupalCreateUser(['administer timologise']));
  }

  /**
   * The defaults show, and a 0% category without an exemption is refused.
   */
  public function testSettingsAreValidatedAndSaved(): void {
    $this->drupalGet('/admin/commerce/config/timologise/gnest');
    $session = $this->assertSession();
    $session->statusCodeEquals(200);

    // Suggested from the gateway's plugin, and journal9's defaults per type.
    $session->fieldValueEquals('payment[map][bank_transfer]', '1');
    $session->fieldValueEquals('documents[settings][2.2][vat_category]', '1');
    $session->fieldValueEquals('documents[settings][2.2][income_classification_type]', 'E3_561_005');
    $session->fieldValueEquals('documents[settings][11.2][income_classification_type]', 'E3_561_003');
    // The series select is built from the instance.
    $session->optionExists('series[map][1.1]', '1');

    $this->submitForm(['documents[settings][2.2][vat_category]' => '7'], 'Save');
    $session->pageTextContains('needs an exemption category');

    $this->submitForm([
      'documents[settings][2.2][vat_category]' => '7',
      'documents[settings][2.2][vat_exemption_category]' => '14',
      'payment[map][bank_transfer]' => '6',
      'series[map][1.1]' => '1',
    ], 'Save');
    $session->pageTextContains('Saved Global NEST.');

    $instance = $this->container->get('entity_type.manager')->getStorage('timologise_instance')->loadUnchanged('gnest');
    $this->assertInstanceOf(TimologiseInstance::class, $instance);
    $this->assertSame(7, $instance->documentSettingsFor('2.2')['vat_category']);
    $this->assertSame(14, $instance->documentSettingsFor('2.2')['vat_exemption_category']);
    $this->assertSame(1, $instance->documentSettingsFor('2.1')['vat_category']);
    $this->assertSame(6, $instance->paymentMethodFor('bank_transfer', 'manual'));
    $this->assertSame(1, $instance->seriesFor('1.1'));
  }

  /**
   * The documents list puts what needs attention first, with a retry.
   */
  public function testDocumentsListOffersRetry(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('timologise_invoice');
    $storage->create([
      'order_id' => 7,
      'instance' => 'gnest',
      'document_type' => '2.1',
      'state' => 'issued',
      'mark' => '400000000000001',
      'document_number' => 'P-1',
      'qr_url' => 'https://example.gr/qr',
      'pdf_url' => 'https://example.gr/pdf',
    ])->save();
    $failed = $storage->create([
      'order_id' => 8,
      'instance' => 'gnest',
      'document_type' => '11.2',
      'state' => 'failed',
      'needs_attention' => TRUE,
      'failure' => 'There are no documents left to issue under the licence.',
    ]);
    $failed->save();

    $this->drupalGet('/admin/commerce/timologise/documents');
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    $session->pageTextContains('There are no documents left to issue under the licence.');
    $session->pageTextContains('P-1');
    $session->linkExists('Retry');

    $this->clickLink('Retry');
    $session->pageTextContains('Queued the document of order 8 again.');
    $storage->resetCache();
    $reloaded = $storage->load($failed->id());
    $this->assertInstanceOf(TimologiseInvoice::class, $reloaded);
    $this->assertTrue((bool) $reloaded->get('queued')->value);
  }

}
