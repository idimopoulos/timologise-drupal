<?php

declare(strict_types=1);

namespace Drupal\timologise\Service;

use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\timologise\Entity\TimologiseInstance;

/**
 * Which business issues for a given store.
 */
class InstanceRepository {

  public function __construct(protected EntityTypeManagerInterface $entityTypeManager) {}

  /**
   * Every configured business.
   *
   * @return \Drupal\timologise\Entity\TimologiseInstance[]
   *   The result.
   */
  public function all(bool $enabledOnly = TRUE): array {
    $instances = [];

    foreach ($this->entityTypeManager->getStorage('timologise_instance')->loadMultiple() as $instance) {
      // Narrowed here rather than trusted: loadMultiple() is typed as returning
      // the generic entity interface, and every caller below wants the methods
      // this class adds.
      if (!$instance instanceof TimologiseInstance) {
        continue;
      }

      if ($enabledOnly && !$instance->status()) {
        continue;
      }

      $instances[] = $instance;
    }

    return $instances;
  }

  /**
   * The business a store issues through, or NULL when none claims it.
   *
   * A store belonging to no business is not an error: a site may sell through
   * one store and run another for something that is not invoiced here. It does
   * mean nothing is issued for its orders, which the admin view says plainly.
   */
  public function forStore(StoreInterface $store): ?TimologiseInstance {
    foreach ($this->all() as $instance) {
      if ($instance->servesStore($store->uuid())) {
        return $instance;
      }
    }

    return NULL;
  }

  /**
   * Stores already claimed by another business.
   *
   * The form uses this to stop two businesses claiming one store, which would
   * make which ΑΦΜ a document is issued under depend on load order.
   *
   * @return array
   *   Store uuid => the label of the business that claims it.
   */
  public function storesClaimedByOthers(?TimologiseInstance $except = NULL): array {
    $claimed = [];

    foreach ($this->all(enabledOnly: FALSE) as $instance) {
      if ($except !== NULL && $instance->id() === $except->id()) {
        continue;
      }

      foreach ($instance->getStoreUuids() as $uuid) {
        $claimed[$uuid] = (string) $instance->label();
      }
    }

    return $claimed;
  }

}
