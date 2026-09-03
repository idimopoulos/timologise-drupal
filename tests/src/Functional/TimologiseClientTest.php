<?php

declare(strict_types=1);

namespace Drupal\Tests\timologise\Functional;

use Drupal\timologise\Client\TimologiseClient;
use Drupal\timologise\Exception\TimologiseException;
use Drupal\Tests\BrowserTestBase;

/**
 * The contract test: is the real API still what we think it is?
 *
 * MockServerClientTest covers the same ground in seconds, against a mock served
 * by Drupal, and is what runs everywhere. This one exists because that mock
 * encodes our *understanding* of the contract and cannot notice when the
 * contract moves. It skips unless an instance has been provisioned, so it costs
 * nothing until somebody wants the answer.
 *
 *   ddev timologise-provision && ddev phpunit tests/src/Functional
 *
 * Worth running before a release, and after any change to the API.
 *
 * @group timologise
 * @group timologise_contract
 */
class TimologiseClientTest extends BrowserTestBase {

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
  protected static $modules = ['key', 'commerce', 'commerce_store', 'commerce_order', 'timologise'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $token = $this->apiToken();

    if ($token === NULL) {
      $this->markTestSkipped('No timologise instance provisioned. Run: ddev timologise-provision');
    }

    // Drupal installs its test site with a default timezone of its own, and
    // PHP's date() follows it. An invoice dated by a site running behind
    // Athens is refused as future-dated by an API that is not, so the site is
    // put in the timezone the books are actually kept in.
    $this->config('system.date')->set('timezone.default', 'Europe/Athens')->save();
    date_default_timezone_set('Europe/Athens');

    $this->token = $token;
  }

  /**
   * The API token the provisioning command left behind.
   *
   * @var string
   */
  protected string $token = '';

  /**
   * The instance the tests call.
   *
   * @var string
   */
  protected string $apiBaseUrl = '';

  /**
   * A client pointed at the provisioned instance.
   */
  protected function client(): TimologiseClient {
    return new TimologiseClient(
      $this->container->get('http_client'),
      $this->container->get('logger.channel.timologise'),
      $this->apiBaseUrl ?: (getenv('TIMOLOGISE_BASE_URL') ?: 'http://timologise-api:8000'),
      $this->token,
    );
  }

  /**
   * The token the provisioning command left behind.
   */
  protected function apiToken(): ?string {
    $fromEnv = getenv('TIMOLOGISE_TOKEN');

    if (is_string($fromEnv) && $fromEnv !== '') {
      return $fromEnv;
    }

    // The repository root, two levels above web/modules/custom/timologise.
    $file = dirname(DRUPAL_ROOT) . '/.ddev/.timologise-token';

    return is_readable($file) ? trim((string) file_get_contents($file)) : NULL;
  }

  /**
   * Describes testItReachesTheConfiguredInstance.
   */
  public function testItReachesTheConfiguredInstance(): void {
    $this->assertTrue($this->client()->ping(), 'The configured token should reach the instance.');
  }

  /**
   * Describes testBadTokenIsRejected.
   */
  public function testBadTokenIsRejected(): void {
    $this->token = '1|definitely-not-a-token';

    $this->assertFalse($this->client()->ping());
  }

  /**
   * Describes testUnconfiguredSiteSaysSoRatherThanFailingObscurely.
   */
  public function testUnconfiguredSiteSaysSoRatherThanFailingObscurely(): void {
    $this->token = '';

    $this->expectException(TimologiseException::class);
    $this->expectExceptionMessage('not configured');

    $this->client()->createDraft([]);
  }

  /**
   * A customer known by ΑΦΜ is answered with, not duplicated.
   */
  public function testUpsertingTheSameCustomerTwiceYieldsOneRecord(): void {
    $customer = [
      'name' => 'Πελάτης Δοκιμής',
      'vat_number' => '090000045',
      'country' => 'GR',
    ];

    $first = $this->client()->upsertCustomer($customer);
    $second = $this->client()->upsertCustomer($customer);

    $this->assertSame($first['data']['id'], $second['data']['id']);
  }

  /**
   * The settings form is built from this.
   *
   * The module names a series, never a document type, so the merchant has to
   * be shown which series produces which.
   */
  public function testItListsTheSeriesAndWhatEachOneIssues(): void {
    $series = $this->client()->listSeries();

    $this->assertNotEmpty($series, 'The provisioned business should carry starter series.');

    foreach ($series as $one) {
      $this->assertArrayHasKey('id', $one);
      $this->assertArrayHasKey('invoice_type', $one);
      $this->assertArrayHasKey('invoice_type_label_en', $one);
      $this->assertFalse($one['archived'], 'Archived series should not be offered by default.');
    }

    $types = array_column($series, 'invoice_type');
    $this->assertContains('1.1', $types, 'A shop needs somewhere to issue a sales invoice.');
  }

  /**
   * Describes testItCanFindTheSeriesForOneType.
   */
  public function testItCanFindTheSeriesForOneType(): void {
    $this->assertSame('1.1', $this->client()->seriesForType('1.1')['invoice_type']);
    $this->assertNull($this->client()->seriesForType('8.1'), 'An unmapped type has no series.');
  }

  /**
   * A draft takes no number, so a shop that retries has lost nothing.
   */
  public function testDraftCostsNothing(): void {
    $draft = $this->createDraft();

    $this->assertSame('draft', $draft['data']['state']);
    $this->assertNull($draft['data']['number']);
    $this->assertNull($draft['data']['mark']);
  }

  /**
   * The reason the flow is two calls.
   *
   * Issuing the same draft twice must answer with the same document rather than
   * spending a second number — a number that could never be recovered.
   */
  public function testIssuingTwiceReturnsTheSameDocument(): void {
    $draft = $this->createDraft();
    $id = $draft['data']['id'];

    try {
      $first = $this->client()->issue($id);
    }
    catch (TimologiseException $e) {
      // The bundled instance holds no AADE credentials, so the document is
      // refused before a number is taken rather than after. That is the
      // contract worth asserting here: an unissuable draft is still a draft,
      // still correctable, and has spent nothing.
      $this->assertSame('not_issuable', $e->getErrorCode());
      $this->assertSame(422, $e->getStatus());
      $this->assertFalse($e->isRetryable(), 'A document AADE would refuse is not fixed by retrying.');

      $unchanged = $this->client()->getInvoice($id);
      $this->assertSame('draft', $unchanged['data']['state']);
      $this->assertNull($unchanged['data']['number']);

      return;
    }

    $second = $this->client()->issue($id);

    $this->assertSame($first['data']['mark'], $second['data']['mark']);
    $this->assertSame($first['data']['number'], $second['data']['number']);
  }

  /**
   * Builds a draft through the API.
   *
   * @return array
   *   The created draft.
   */
  protected function createDraft(): array {
    $series = getenv('TIMOLOGISE_SERIES_ID');

    return $this->client()->createDraft([
      'series_id' => $series !== FALSE && $series !== '' ? (int) $series : 1,
      'issue_date' => date('Y-m-d'),
      'lines' => [
        [
          'description' => 'Υπηρεσίες',
          'quantity' => '1',
          'measurement_unit' => 1,
          'unit_price' => '100',
          'vat_category' => 1,
          'income_classification_type' => 'E3_561_001',
          'income_classification_category' => 'category1_1',
        ],
      ],
    ]);
  }

}
