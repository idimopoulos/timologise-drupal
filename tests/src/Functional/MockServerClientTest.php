<?php

declare(strict_types=1);

namespace Drupal\Tests\timologise\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\key\KeyInterface;
use Drupal\timologise\Entity\TimologiseInstance;
use TimologiseOnline\Client\TimologiseClient;
use TimologiseOnline\Client\TimologiseException;

/**
 * The library's client, as the module builds it, against the mock instance.
 *
 * A real HTTP round trip through Drupal's Guzzle (PSR-18) and Guzzle's PSR-17
 * factories, with the token from the key module, to the mock routes served by
 * the site itself, which answer through the library's FakeApi. The protocol
 * is tested in the kernel tests; this proves the wiring.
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
   * The client the module builds, for a business keyed with $token.
   */
  protected function client(?string $token = NULL): TimologiseClient {
    $storage = $this->container->get('entity_type.manager')->getStorage('key');
    $key = $storage->load('token') ?? $storage->create([
      'id' => 'token',
      'label' => 'Token',
      'key_type' => 'authentication',
      'key_provider' => 'config',
    ]);
    assert($key instanceof KeyInterface);
    $key->setKeyValue($token ?? self::TOKEN);
    $key->save();

    $instance = TimologiseInstance::create([
      'id' => 'mock',
      'label' => 'Mock',
      'base_url' => $this->baseUrl . '/timologise-mock',
      'key' => 'token',
    ]);

    return $this->container->get('timologise.client_factory')->forInstance($instance);
  }

  /**
   * A draft payload the mock accepts: a retail receipt (series 3).
   *
   * @return array
   *   The payload.
   */
  protected function payload(): array {
    return [
      'series_id' => 3,
      'external_reference' => 'drupal:test:order-' . $this->randomMachineName(),
      'lines' => [
        [
          'description' => 'Thing',
          'quantity' => 1,
          'measurement_unit' => 1,
          'unit_price' => 100,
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
      $this->assertSame('invalid_token', $e->errorCode());
      $this->assertSame(401, $e->status());
    }
  }

  /**
   * Issuing twice answers with the same ΜΑΡΚ, and one document exists.
   */
  public function testIssuingTwiceAnswersWithTheSameMark(): void {
    $draft = $this->client()->createDraft($this->payload());
    $this->assertNull($draft->number);

    $first = $this->client()->issue($draft->id);
    $second = $this->client()->issue($draft->id);

    $this->assertNotNull($first->mark);
    $this->assertSame($first->mark, $second->mark);
    $this->assertSame($first->number, $second->number);

    // The site under test wrote the state in another process.
    $this->container->get('state')->resetCache();
    $this->assertCount(1, $this->container->get('timologise_mock_server.server')->drafts());
  }

  /**
   * The link is minted once issued, and stays the same.
   */
  public function testDocumentLinkIsStable(): void {
    $id = $this->client()->createDraft($this->payload())->id;

    try {
      $this->client()->link($id);
      $this->fail('An unissued document has no address.');
    }
    catch (TimologiseException $e) {
      $this->assertSame('not_transmitted', $e->errorCode());
    }

    $this->client()->issue($id);
    $first = $this->client()->link($id);
    $this->assertNotEmpty($first->url);
    $this->assertSame($first->url, $this->client()->link($id)->url);
  }

  /**
   * The series list is what the settings form is built from.
   */
  public function testSeriesCarryTheTypeTheyIssue(): void {
    $types = array_map(static fn ($series): string => $series->invoiceType, $this->client()->listSeries());

    $this->assertContains('1.1', $types);
    $this->assertContains('11.1', $types);
  }

  /**
   * A refusal carries the code a caller branches on.
   */
  public function testValidationRefusalIsNotRetryable(): void {
    try {
      $this->client()->createDraft(['series_id' => 1, 'external_reference' => 'x', 'lines' => []]);
      $this->fail('An empty document should be refused.');
    }
    catch (TimologiseException $e) {
      $this->assertSame('validation_failed', $e->errorCode());
      $this->assertFalse($e->isRetryable());
      $this->assertStringContainsString('lines', $e->getMessage());
    }
  }

  /**
   * A failure a test arms reaches the client with its code.
   */
  public function testArmedFailureIsReportedAsRetryable(): void {
    $this->container->get('timologise_mock_server.server')
      ->failNextCall('issue_in_progress', 409, 'Still transmitting.');

    try {
      $this->client()->createDraft($this->payload());
      $this->fail('The armed failure should have been raised.');
    }
    catch (TimologiseException $e) {
      $this->assertSame('issue_in_progress', $e->errorCode());
      $this->assertTrue($e->isRetryable());
    }
  }

}
