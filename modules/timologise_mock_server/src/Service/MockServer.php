<?php

declare(strict_types=1);

namespace Drupal\timologise_mock_server\Service;

use Drupal\Core\State\StateInterface;
use TimologiseOnline\Testing\FakeApi;

/**
 * The mock instance's state and controls.
 *
 * The answering is timologise/php-client's shared fake
 * (TimologiseOnline\Testing\FakeApi), which the library holds to the API's
 * openapi.json, so this mock cannot drift from the API on its own. What stays
 * here is Drupal's side: the state it lives in, the token, and the methods the
 * module's tests drive. Everything else the fake can do -- every scenario,
 * scoped to a document or a series, licence and registry states -- is on
 * api().
 */
class MockServer {

  /**
   * The state key of the token.
   */
  private const TOKEN = 'timologise_mock_server.token';

  /**
   * The state key of the fake's state.
   */
  private const FAKE = 'timologise_mock_server.fake';

  /**
   * The series a fresh mock has, as this mock always had them.
   */
  private const DEFAULT_SERIES = [
    ['id' => 1, 'code' => 'A', 'invoice_type' => '1.1'],
    ['id' => 2, 'code' => 'ΤΠΥ', 'invoice_type' => '2.1'],
    ['id' => 3, 'code' => 'ΑΛΠ', 'invoice_type' => '11.1'],
    ['id' => 4, 'code' => 'ΠΙ', 'invoice_type' => '5.1'],
  ];

  /**
   * Constructs the mock.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   Drupal state.
   */
  public function __construct(protected StateInterface $state) {}

  /**
   * Starts answering to a token, with nothing issued yet.
   *
   * @param string $token
   *   The token the mock accepts.
   * @param list<array{code: string, invoice_type: string, id?: int}> $series
   *   The series it offers; four by default (1.1, 2.1, 11.1, 5.1).
   */
  public function start(string $token, array $series = []): void {
    $this->state->set(self::TOKEN, $token);
    $this->state->delete(self::FAKE);
    $this->api()->reset($series ?: self::DEFAULT_SERIES);
  }

  /**
   * Stops answering and forgets everything.
   */
  public function stop(): void {
    $this->state->delete(self::TOKEN);
    $this->state->delete(self::FAKE);
  }

  /**
   * Whether the mock has been started.
   */
  public function isStarted(): bool {
    $this->state->resetCache();
    $token = $this->state->get(self::TOKEN);

    return is_string($token) && $token !== '';
  }

  /**
   * The shared fake, over Drupal state and the started token.
   */
  public function api(): FakeApi {
    $token = (string) $this->state->get(self::TOKEN, '');

    return new FakeApi(new DrupalStateStore($this->state, self::FAKE), $token, $token);
  }

  /**
   * Makes the next call fail with an error code, so a test can exercise it.
   *
   * @param string $code
   *   The error code.
   * @param int $status
   *   The HTTP status.
   * @param string|null $detail
   *   The sentence; NULL for the instance's own where it has a fixed one.
   */
  public function failNextCall(string $code, int $status, ?string $detail = NULL): void {
    $this->api()->failNextCall($code, $status, $detail);
  }

  /**
   * The series it offers, as the API describes them.
   *
   * @return list<array<string, mixed>>
   *   The series.
   */
  public function series(): array {
    return $this->api()->series();
  }

  /**
   * Every document it holds, by id, as the API describes them.
   *
   * @return array<int, array<string, mixed>>
   *   The documents.
   */
  public function drafts(): array {
    return $this->api()->documents();
  }

  /**
   * One document, as the API describes it.
   *
   * @return array<string, mixed>|null
   *   The document, or NULL.
   */
  public function document(int $id): ?array {
    return $this->api()->document($id);
  }

}
