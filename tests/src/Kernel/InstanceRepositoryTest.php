<?php

declare(strict_types=1);

namespace Drupal\Tests\timologise\Kernel;

use Drupal\commerce_store\Entity\Store;
use Drupal\commerce_store\Entity\StoreType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\timologise\Entity\TimologiseInstance;

/**
 * Which business issues for which store.
 *
 * @group timologise
 */
class InstanceRepositoryTest extends KernelTestBase {

  /**
   * Modules to install for the test.
   *
   * @var string[]
   */
  protected static $modules = [
    'system', 'user', 'options', 'field', 'address', 'entity',
    // commerce_store carries a path base field, so the field type must exist
    // even though this test installs none of that module's own config.
    'path', 'path_alias',
    'commerce', 'commerce_price', 'commerce_store', 'key', 'timologise',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('commerce_store');

    // The store type is created rather than installed from commerce_store's
    // configuration: that config brings a views listing and its form displays,
    // none of which this test needs, and all of which drag in modules that
    // have nothing to do with which business claims which store.
    StoreType::create(['id' => 'online', 'label' => 'Online'])->save();
  }

  /**
   * A Commerce store for a business to claim.
   */
  protected function store(string $name): Store {
    $store = Store::create([
      'type' => 'online',
      'name' => $name,
      'mail' => 'shop@example.gr',
      'default_currency' => 'EUR',
      'address' => ['country_code' => 'GR'],
    ]);
    $store->save();

    return $store;
  }

  /**
   * A configured business.
   *
   * @param string $id
   *   The machine name to give it.
   * @param string[] $storeUuids
   *   The stores it claims.
   * @param array $values
   *   Anything else to set on it.
   */
  protected function instance(string $id, array $storeUuids, array $values = []): TimologiseInstance {
    $instance = TimologiseInstance::create($values + [
      'id' => $id,
      'label' => ucfirst($id),
      'status' => TRUE,
      'base_url' => 'http://timologise-api:8000',
      'key' => 'token',
      'stores' => $storeUuids,
    ]);
    $instance->save();

    return $instance;
  }

  /**
   * Describes testStoreFindsTheBusinessThatClaimsIt.
   */
  public function testStoreFindsTheBusinessThatClaimsIt(): void {
    $shop = $this->store('Shop');
    $this->instance('acme', [$shop->uuid()]);

    $found = $this->container->get('timologise.instances')->forStore($shop);

    $this->assertNotNull($found);
    $this->assertSame('acme', $found->id());
  }

  /**
   * Not an error: a site may run a store that is not invoiced here.
   */
  public function testUnclaimedStoreFindsNothing(): void {
    $this->assertNull(
      $this->container->get('timologise.instances')->forStore($this->store('Unclaimed')),
    );
  }

  /**
   * Two businesses, each with its own token.
   *
   * The case settings hung on a single site could not express.
   */
  public function testTwoStoresCanIssueThroughDifferentBusinesses(): void {
    $first = $this->store('First');
    $second = $this->store('Second');

    $this->instance('one', [$first->uuid()]);
    $this->instance('two', [$second->uuid()]);

    $repository = $this->container->get('timologise.instances');

    $this->assertSame('one', $repository->forStore($first)->id());
    $this->assertSame('two', $repository->forStore($second)->id());
  }

  /**
   * Describes testDisabledBusinessIssuesNothing.
   */
  public function testDisabledBusinessIssuesNothing(): void {
    $shop = $this->store('Shop');
    $this->instance('acme', [$shop->uuid()], ['status' => FALSE]);

    $this->assertNull($this->container->get('timologise.instances')->forStore($shop));
  }

  /**
   * Reports a store already claimed by another business.
   *
   * The form uses this to stop two businesses claiming one store, which would
   * make which ΑΦΜ a document is issued under depend on load order.
   */
  public function testItReportsStoresAlreadyClaimedByOthers(): void {
    $shop = $this->store('Shop');
    $mine = $this->instance('mine', []);
    $this->instance('theirs', [$shop->uuid()]);

    $claimed = $this->container->get('timologise.instances')->storesClaimedByOthers($mine);

    $this->assertArrayHasKey($shop->uuid(), $claimed);
    $this->assertSame('Theirs', $claimed[$shop->uuid()]);
  }

  /**
   * A business does not report its own stores as taken.
   *
   * Otherwise editing one would fail validation against itself.
   */
  public function testBusinessDoesNotClaimAgainstItself(): void {
    $shop = $this->store('Shop');
    $mine = $this->instance('mine', [$shop->uuid()]);

    $this->assertSame(
      [],
      $this->container->get('timologise.instances')->storesClaimedByOthers($mine),
    );
  }

  /**
   * The series map answers per document type.
   *
   * Choosing a series is choosing a document type, so this mapping is the
   * whole of what the module knows about what it may issue.
   */
  public function testTheSeriesMapAnswersPerDocumentType(): void {
    // Document types carry a dot, which configuration keys may not, so the
    // mapping is stored as a list of rows rather than keyed by type.
    $instance = $this->instance('acme', []);
    $instance->setSeriesMap(['1.1' => 7, '11.1' => 9])->save();

    $this->assertSame(7, $instance->seriesFor('1.1'));
    $this->assertSame(9, $instance->seriesFor('11.1'));
    $this->assertNull($instance->seriesFor('2.1'), 'An unmapped type must not fall back to another.');
  }

  /**
   * Configuration carries the key's name, never the token.
   */
  public function testConfigurationCarriesTheKeyNameAndNotTheToken(): void {
    $this->instance('acme', [], ['key' => 'timologise_token']);

    $exported = $this->config('timologise.instance.acme')->get();

    $this->assertSame('timologise_token', $exported['key']);
    $this->assertArrayNotHasKey('token', $exported);
  }

}
