<?php

declare(strict_types=1);

namespace Drupal\timologise\Client;

use Drupal\timologise\Exception\TimologiseException;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use Psr\Log\LoggerInterface;

/**
 * Talks to timologise.online.
 *
 * Issuing is two calls and the split is the point: creating a draft costs
 * nothing, so a lost response costs at worst a spare draft, while issuing names
 * a document that already exists and can therefore be answered from that
 * document's state rather than by transmitting a second time. Numbering in
 * Greek invoicing is gapless by law, so a double transmission is not a tidiness
 * problem — it is a document number that cannot be recovered.
 *
 * That is why this class never wraps the two calls into one method. A caller
 * that holds a draft id can always retry safely; a caller that does not, cannot.
 *
 * Built per business by {@see \Drupal\timologise\Service\ClientFactory}
 * rather than registered as one shared service: a site with two ΑΦΜ has two
 * tokens, and a client that read its credentials from global configuration
 * could only ever speak for one of them.
 */
class TimologiseClient {

  public function __construct(
    protected ClientInterface $httpClient,
    protected LoggerInterface $logger,
    protected string $baseUrl,
    protected string $token,
    protected int $timeout = 30,
  ) {}

  /**
   * Stage one: create a draft.
   *
   * Cheap to repeat: no number is taken and nothing reaches AADE.
   *
   * @param array<string, mixed> $invoice
   *
   * @return array<string, mixed>
   *   The created draft, whose 'id' stage two needs.
   */
  public function createDraft(array $invoice): array {
    return $this->request('POST', 'invoices', $invoice);
  }

  /**
   * Stage two: issue a draft.
   *
   * Safe to repeat for the same id.
   *
   * A document already transmitted answers with the ΜΑΡΚ it was given, so a
   * retry after a lost response is indistinguishable from the first success —
   * which is the whole reason the flow is shaped this way.
   *
   * @return array<string, mixed>
   */
  public function issue(int|string $draftId): array {
    return $this->request('POST', "invoices/{$draftId}/issue");
  }

  /**
   * @return array<string, mixed>
   */
  public function getInvoice(int|string $id): array {
    return $this->request('GET', "invoices/{$id}");
  }

  /**
   * Send the document to its customer.
   *
   * The language is deliberately not passed unless the caller means it: the API
   * works it out from the customer, which is a better answer than anything a
   * shop's locale could offer.
   *
   * @param list<array{name?: string|null, email: string}> $recipients
   *
   * @return array<string, mixed>
   */
  public function send(int|string $id, array $recipients, ?string $language = NULL): array {
    $payload = ['recipients' => $recipients];

    if ($language !== NULL) {
      $payload['language'] = $language;
    }

    return $this->request('POST', "invoices/{$id}/send", $payload);
  }

  /**
   * Find or create the counterparty.
   *
   * The API answers with the existing record when the ΑΦΜ is already known, so
   * a shop that cannot tell whether it has sold to this customer before does
   * not have to: asking twice is the same as asking once.
   *
   * @param array<string, mixed> $customer
   *
   * @return array<string, mixed>
   */
  public function upsertCustomer(array $customer): array {
    return $this->request('POST', 'customers', $customer);
  }

  /**
   * The series this business can issue under, and the type each one produces.
   *
   * The module never names a document type to the API — it names a series, and
   * the series decides. So this is what the settings form is built from: the
   * merchant maps each type the shop can produce to one of these.
   *
   * @param bool $includeArchived
   *   Archived series may not be issued under, but are needed to explain a
   *   saved mapping that points at one.
   *
   * @return list<array<string, mixed>>
   */
  public function listSeries(bool $includeArchived = FALSE): array {
    $response = $this->request('GET', 'series', NULL, $includeArchived ? ['include_archived' => 1] : []);

    return $response['data'] ?? [];
  }

  /**
   * The series to issue a given document type under, or NULL when the merchant
   * has not mapped one.
   *
   * @return array<string, mixed>|null
   */
  public function seriesForType(string $invoiceType): ?array {
    $matches = $this->request('GET', 'series', NULL, ['invoice_type' => $invoiceType])['data'] ?? [];

    return $matches[0] ?? NULL;
  }

  /**
   * Whether the configured credentials actually work.
   *
   * Used by the settings form, so somebody finds out at the moment they save
   * rather than at the moment a customer is waiting for an invoice.
   */
  public function ping(): bool {
    try {
      $this->request('GET', 'invoices', NULL, ['per_page' => 1]);

      return TRUE;
    }
    catch (TimologiseException) {
      return FALSE;
    }
  }

  /**
   * @param array<string, mixed>|null $body
   * @param array<string, mixed> $query
   *
   * @return array<string, mixed>
   */
  protected function request(string $method, string $path, ?array $body = NULL, array $query = []): array {
    if ($this->baseUrl === '' || $this->token === '') {
      throw new TimologiseException('Timologise is not configured: set the instance URL and a key holding the token.', 'not_configured');
    }

    $options = [
      'headers' => [
        'Authorization' => 'Bearer ' . $this->token,
        'Accept' => 'application/json',
      ],
      'timeout' => $this->timeout,
      'http_errors' => FALSE,
    ];

    if ($body !== NULL) {
      $options['json'] = $body;
    }

    if ($query !== []) {
      $options['query'] = $query;
    }

    try {
      $response = $this->httpClient->request($method, "{$this->baseUrl}/api/v1/{$path}", $options);
    }
    catch (RequestException $e) {
      // Never logged with the payload: it carries the customer's name, address
      // and ΑΦΜ, and a watchdog table is the wrong place for a second copy of
      // somebody's counterparties.
      $this->logger->error('Timologise request failed: @method @path — @message', [
        '@method' => $method,
        '@path' => $path,
        '@message' => $e->getMessage(),
      ]);

      throw new TimologiseException($e->getMessage(), 'unreachable', 0);
    }

    $status = $response->getStatusCode();
    $decoded = json_decode((string) $response->getBody(), TRUE);
    $decoded = is_array($decoded) ? $decoded : [];

    if ($status >= 200 && $status < 300) {
      return $decoded;
    }

    $code = $decoded['error']['code'] ?? 'http_' . $status;
    $detail = $decoded['error']['detail'] ?? 'The request was refused.';

    // A validation refusal that does not say which field is unactionable, and
    // the fields are the whole content of the answer. Folded into the message
    // so it survives being logged, caught and re-thrown by a caller that only
    // kept the string.
    if (isset($decoded['problems']) && is_array($decoded['problems'])) {
      $fields = [];

      foreach ($decoded['problems'] as $field => $messages) {
        $fields[] = $field . ': ' . implode(' ', (array) $messages);
      }

      if ($fields !== []) {
        $detail .= ' (' . implode('; ', $fields) . ')';
      }
    }

    $this->logger->warning('Timologise refused @method @path: @code — @detail', [
      '@method' => $method,
      '@path' => $path,
      '@code' => $code,
      '@detail' => $detail,
    ]);

    throw new TimologiseException($detail, (string) $code, $status, $decoded);
  }

}
