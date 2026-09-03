<?php

declare(strict_types=1);

namespace Drupal\timologise_mock_server\Service;

use Drupal\Core\State\StateInterface;

/**
 * The state a mock instance holds between requests.
 *
 * This encodes our understanding of the API's contract — the two-stage issue
 * flow, the replay behaviour, the error shapes. That is its value and also its
 * risk: a mock cannot tell you the contract has changed. The live contract test
 * against a real instance is what does that, which is why it is kept rather
 * than replaced by this.
 */
class MockServer {

  private const TOKEN = 'timologise_mock_server.token';
  private const DRAFTS = 'timologise_mock_server.drafts';
  private const SERIES = 'timologise_mock_server.series';
  private const CUSTOMERS = 'timologise_mock_server.customers';
  private const NEXT_FAILURE = 'timologise_mock_server.next_failure';

  public function __construct(protected StateInterface $state) {}

  /**
   * Starts a mock instance with the given token and series.
   *
   * @param string $token
   *   The bearer token it will accept.
   * @param array $series
   *   Each entry an id, code and invoice_type.
   */
  public function start(string $token, array $series = []): void {
    $this->state->set(self::TOKEN, $token);
    $this->state->set(self::SERIES, $series ?: [
      ['id' => 1, 'code' => 'A', 'invoice_type' => '1.1'],
      ['id' => 2, 'code' => 'ΤΠΥ', 'invoice_type' => '2.1'],
      ['id' => 3, 'code' => 'ΑΛΠ', 'invoice_type' => '11.1'],
      ['id' => 4, 'code' => 'ΠΙ', 'invoice_type' => '5.1'],
    ]);
    $this->state->set(self::DRAFTS, []);
    $this->state->set(self::CUSTOMERS, []);
    $this->state->delete(self::NEXT_FAILURE);
  }

  /**
   * Forgets everything, so one test cannot see another's documents.
   */
  public function stop(): void {
    foreach ([self::TOKEN, self::DRAFTS, self::SERIES, self::CUSTOMERS, self::NEXT_FAILURE] as $key) {
      $this->state->delete($key);
    }
  }

  /**
   * Makes the next call fail, so a test can exercise a refusal.
   *
   * @param string $code
   *   The error code the API would answer with.
   * @param int $status
   *   The HTTP status.
   * @param string $detail
   *   The sentence the API would give.
   */
  public function failNextCall(string $code, int $status, string $detail = 'Refused.'): void {
    $this->state->set(self::NEXT_FAILURE, [
      'code' => $code,
      'status' => $status,
      'detail' => $detail,
    ]);
  }

  /**
   * The failure a test has armed, consumed as it is read.
   *
   * @return array|null
   *   The failure, or NULL when none is armed.
   */
  public function takeArmedFailure(): ?array {
    $failure = $this->state->get(self::NEXT_FAILURE);
    $this->state->delete(self::NEXT_FAILURE);

    return is_array($failure) ? $failure : NULL;
  }

  /**
   * Whether the presented token is the one this instance accepts.
   *
   * @param string|null $presented
   *   The bearer token from the request.
   *
   * @return bool
   *   TRUE when it matches.
   */
  public function accepts(?string $presented): bool {
    $expected = $this->state->get(self::TOKEN);

    return is_string($expected) && $expected !== '' && $presented === $expected;
  }

  /**
   * The series this instance holds.
   *
   * @return array
   *   The series.
   */
  public function series(): array {
    $series = $this->state->get(self::SERIES, []);

    return is_array($series) ? $series : [];
  }

  /**
   * Records a draft and answers with it.
   *
   * @param array $payload
   *   What the client sent.
   *
   * @return array
   *   The draft, as the API would describe it.
   */
  public function createDraft(array $payload): array {
    $drafts = $this->drafts();
    $id = count($drafts) + 1;

    $drafts[$id] = [
      'id' => $id,
      'state' => 'draft',
      // Null until a number is allocated, which is what the real API returns
      // and what an integration checks to know whether it has been issued.
      'number' => NULL,
      'mark' => NULL,
      'series_id' => $payload['series_id'] ?? NULL,
      'correlated_invoice_id' => $payload['correlated_invoice_id'] ?? NULL,
      'lines' => $payload['lines'] ?? [],
    ];

    $this->state->set(self::DRAFTS, $drafts);

    return $drafts[$id];
  }

  /**
   * Issues a draft, or replays what happened the first time.
   *
   * The behaviour the whole integration rests on: issuing a document that has
   * already been transmitted answers with the ΜΑΡΚ it was given rather than
   * transmitting a second one.
   *
   * @param int $id
   *   The draft id.
   *
   * @return array|null
   *   The document, or NULL when no such draft exists.
   */
  public function issue(int $id): ?array {
    $drafts = $this->drafts();

    if (!isset($drafts[$id])) {
      return NULL;
    }

    if ($drafts[$id]['state'] === 'transmitted') {
      return $drafts[$id];
    }

    $drafts[$id]['state'] = 'transmitted';
    $drafts[$id]['number'] = 'A-' . $id;
    $drafts[$id]['mark'] = (string) (400000000000000 + $id);
    $drafts[$id]['uid'] = 'UID-' . $id;
    $drafts[$id]['qr_url'] = 'https://example.gr/qr/' . $id;

    $this->state->set(self::DRAFTS, $drafts);

    return $drafts[$id];
  }

  /**
   * One document, as the API would answer.
   *
   * @param int $id
   *   The document id.
   *
   * @return array|null
   *   The document, or NULL when it does not exist.
   */
  public function document(int $id): ?array {
    return $this->drafts()[$id] ?? NULL;
  }

  /**
   * Every document this instance has been asked to make.
   *
   * @return array
   *   The documents, keyed by id.
   */
  public function drafts(): array {
    $drafts = $this->state->get(self::DRAFTS, []);

    return is_array($drafts) ? $drafts : [];
  }

  /**
   * The public address of a document, minted once and then stable.
   *
   * A link already given to a customer must keep working, so asking twice
   * returns the same address rather than rotating it.
   *
   * @param int $id
   *   The document id.
   *
   * @return string
   *   The address.
   */
  public function shareUrl(int $id): string {
    $drafts = $this->drafts();

    if (!isset($drafts[$id]['share_url'])) {
      $drafts[$id]['share_url'] = 'https://example.gr/d/token-' . $id;
      $this->state->set(self::DRAFTS, $drafts);
    }

    return $drafts[$id]['share_url'];
  }

  /**
   * Finds or creates a counterparty, as the real endpoint does.
   *
   * @param array $payload
   *   What the client sent.
   *
   * @return array
   *   The customer, and whether it was created.
   */
  public function upsertCustomer(array $payload): array {
    $customers = $this->state->get(self::CUSTOMERS, []);
    $customers = is_array($customers) ? $customers : [];
    $vat = (string) ($payload['vat_number'] ?? '');

    foreach ($customers as $customer) {
      if ($vat !== '' && ($customer['vat_number'] ?? NULL) === $vat) {
        return ['customer' => $customer, 'created' => FALSE];
      }
    }

    $customer = $payload + ['id' => count($customers) + 1];
    $customers[] = $customer;
    $this->state->set(self::CUSTOMERS, $customers);

    return ['customer' => $customer, 'created' => TRUE];
  }

}
