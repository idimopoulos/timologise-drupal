<?php

declare(strict_types=1);

namespace Drupal\timologise_mock_server\Service;

use Drupal\Core\State\StateInterface;
use TimologiseOnline\Testing\StateStore;

/**
 * Keeps the shared fake's state in Drupal state.
 *
 * State rather than memory, because the mock is answered by the site under
 * test -- another process than the test that arms it and reads it back.
 */
final class DrupalStateStore implements StateStore {

  /**
   * Constructs the store.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   Drupal state.
   * @param string $key
   *   The state key the fake lives under.
   */
  public function __construct(
    private readonly StateInterface $state,
    private readonly string $key,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function update(callable $change): mixed {
    // Read fresh: the other process may have written since this one cached
    // it, and writing a stale copy back would lose what it did.
    $this->state->resetCache();
    $current = $this->state->get($this->key, []);

    [$next, $result] = $change(is_array($current) ? $current : []);

    $this->state->set($this->key, $next);

    return $result;
  }

}
