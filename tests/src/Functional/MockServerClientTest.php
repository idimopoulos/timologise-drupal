<?php

declare(strict_types=1);

namespace Drupal\Tests\timologise\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\timologise\Client\TimologiseClient;
use Drupal\timologise\Exception\TimologiseException;

/**
 * The client against a mock instance served by Drupal itself.
 *
 * A real HTTP round trip, so the client, its headers, its error handling and
 * the shapes it expects are all genuinely exercised — but with no instance to
 * raise, no sibling repository to find and no provisioning step. These run
 * anywhere, in seconds.
 *
 * What they cannot tell you is that the real API still behaves this way. The
 * mock encodes our understanding of the contract; TimologiseClientTest, which
 * skips unless an instance is provisioned, is what checks that understanding.
 *
 * @group timologise
 */
class MockServerClientTest extends BrowserTestBase {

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
  protected static $modules = ['key', 'timologise', 'timologise_mock_server'];

  /**
   * The token the mock instance accepts.
   */
  protected const TOKEN = '1|mock-token';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->container->get('timologise_mock_server.server')->start(self::TOKEN);
  }

  /**
   * A client pointed at the mock instance.
   *
   * @param string|null $token
   *   A token to present instead of the accepted one.
   *
   * @return \Drupal\timologise\Client\TimologiseClient
   *   The client.
   */
  protected function client(?string $token = NULL): TimologiseClient {
    return new TimologiseClient(
      $this->container->get('http_client'),
      $this->container->get('logger.channel.timologise'),
      $this->baseUrl . '/timologise-mock',
      $token ?? self::TOKEN,
    );
  }

  /**
   * A draft payload the mock will accept.
   *
   * @return array
   *   The payload.
   */
  protected function payload(): array {
    // A retail receipt (series 3), which names no counterparty; its line
    // carries the unit and VAT category the instance requires. The issue_date
    // is ignored, as the instance ignores it.
    return [
      'series_id' => 3,
      'issue_date' => date('Y-m-d'),
      'lines' => [
        [
          'description' => 'Thing',
          'quantity' => '1',
          'measurement_unit' => 1,
          'unit_price' => '100',
          'vat_category' => 1,
        ],
      ],
    ];
  }

  /**
   * The credentials reach the instance.
   */
  public function testPingReachesTheInstance(): void {
    $this->assertTrue($this->client()->ping());
  }

  /**
   * A token the instance does not know is refused, in the documented shape.
   */
  public function testBadTokenIsRefused(): void {
    $this->assertFalse($this->client('1|wrong')->ping());

    try {
      $this->client('1|wrong')->createDraft($this->payload());
      $this->fail('A bad token should be refused.');
    }
    catch (TimologiseException $e) {
      $this->assertSame('invalid_token', $e->getErrorCode());
      $this->assertSame(401, $e->getStatus());
    }
  }

  /**
   * A draft takes no number, so a retry of stage one costs nothing.
   */
  public function testDraftTakesNoNumber(): void {
    $draft = $this->client()->createDraft($this->payload());

    $this->assertSame('draft', $draft['data']['state']);
    $this->assertNull($draft['data']['number']);
    $this->assertNull($draft['data']['mark']);
  }

  /**
   * The behaviour the whole integration rests on.
   */
  public function testIssuingTwiceAnswersWithTheSameMark(): void {
    $id = $this->client()->createDraft($this->payload())['data']['id'];

    $first = $this->client()->issue($id)['data'];
    $second = $this->client()->issue($id)['data'];

    $this->assertNotNull($first['mark']);
    $this->assertSame($first['mark'], $second['mark']);
    $this->assertSame($first['number'], $second['number']);

    // And only one document exists, not two. The state cache is reset first:
    // the site under test wrote it in another process, and this one is still
    // holding what it read before the request.
    $this->container->get('state')->resetCache();
    $this->assertCount(1, $this->container->get('timologise_mock_server.server')->drafts());
  }

  /**
   * A document gets a public address only when one is asked for.
   */
  public function testDocumentAddressIsMintedOnRequestAndThenStable(): void {
    $id = $this->client()->createDraft($this->payload())['data']['id'];

    // Nothing to show before it is transmitted.
    try {
      $this->client()->link($id);
      $this->fail('An unissued document has no address.');
    }
    catch (TimologiseException $e) {
      $this->assertSame('not_transmitted', $e->getErrorCode());
    }

    $this->client()->issue($id);

    $first = $this->client()->link($id);
    $this->assertNotEmpty($first['url']);
    $this->assertSame($first['url'] . '/pdf', $first['pdf_url']);

    // A link already given to a customer must keep working.
    $this->assertSame($first['url'], $this->client()->link($id)['url']);
  }

  /**
   * The series list is what a settings form is built from.
   */
  public function testSeriesCarryTheTypeTheyIssue(): void {
    $series = $this->client()->listSeries();

    $this->assertNotEmpty($series);
    $this->assertContains('1.1', array_column($series, 'invoice_type'));
    $this->assertSame('1.1', $this->client()->seriesForType('1.1')['invoice_type']);
    $this->assertNull($this->client()->seriesForType('8.1'));
  }

  /**
   * A customer known by ΑΦΜ is answered with, never duplicated.
   */
  public function testSameCustomerTwiceIsOneRecord(): void {
    $customer = ['name' => 'Πελάτης', 'vat_number' => '090000045', 'country' => 'GR'];

    $first = $this->client()->upsertCustomer($customer);
    $second = $this->client()->upsertCustomer($customer);

    $this->assertSame($first['data']['id'], $second['data']['id']);
  }

  /**
   * A refusal carries the code a caller branches on, and its fields.
   */
  public function testValidationRefusalNamesTheField(): void {
    try {
      $this->client()->createDraft(['series_id' => 1, 'lines' => []]);
      $this->fail('An empty document should be refused.');
    }
    catch (TimologiseException $e) {
      $this->assertSame('validation_failed', $e->getErrorCode());
      $this->assertFalse($e->isRetryable());
      // The fields are the whole content of the answer.
      $this->assertStringContainsString('lines', $e->getMessage());
    }
  }

  /**
   * A refusal a test arms, so retry handling can be exercised.
   */
  public function testArmedFailureIsReportedAsRetryable(): void {
    $this->container->get('timologise_mock_server.server')
      ->failNextCall('issue_in_progress', 409, 'Still transmitting.');

    try {
      $this->client()->createDraft($this->payload());
      $this->fail('The armed failure should have been raised.');
    }
    catch (TimologiseException $e) {
      $this->assertSame('issue_in_progress', $e->getErrorCode());
      $this->assertTrue($e->isRetryable(), 'A document still transmitting is worth retrying.');
    }
  }

  /**
   * An unconfigured client says so rather than failing obscurely.
   */
  public function testUnconfiguredClientSaysSo(): void {
    $client = new TimologiseClient(
      $this->container->get('http_client'),
      $this->container->get('logger.channel.timologise'),
      '',
      '',
    );

    $this->expectException(TimologiseException::class);
    $this->expectExceptionMessage('not configured');

    $client->createDraft($this->payload());
  }

}
