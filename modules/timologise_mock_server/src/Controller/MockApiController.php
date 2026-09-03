<?php

declare(strict_types=1);

namespace Drupal\timologise_mock_server\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\timologise_mock_server\Service\MockServer;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Answers as the timologise.online API would.
 *
 * Every refusal takes the shape the real API uses — a code and a detail under
 * an "error" key — because an integration branches on that code, and a mock
 * that refuses differently would let a client ship with error handling that
 * has never been exercised against the thing it will meet.
 */
class MockApiController extends ControllerBase {

  public function __construct(protected MockServer $server) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('timologise_mock_server.server'));
  }

  /**
   * Refuses the call unless it carries the token this instance accepts.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse|null
   *   A refusal, or NULL when the call may proceed.
   */
  protected function guard(Request $request): ?JsonResponse {
    $header = (string) $request->headers->get('Authorization', '');
    $presented = $header === '' ? NULL : preg_replace('/^Bearer\s+/i', '', $header);

    if (!$this->server->accepts($presented)) {
      return $this->refuse('invalid_token', 'The token is not recognised.', 401);
    }

    // A test may arm a refusal to exercise the client's error handling.
    $armed = $this->server->takeArmedFailure();

    return $armed === NULL
      ? NULL
      : $this->refuse($armed['code'], $armed['detail'], $armed['status']);
  }

  /**
   * The body of a request, decoded.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return array
   *   The body.
   */
  protected function body(Request $request): array {
    $decoded = json_decode((string) $request->getContent(), TRUE);

    return is_array($decoded) ? $decoded : [];
  }

  /**
   * The series this instance holds.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The series.
   */
  public function series(Request $request): JsonResponse {
    if ($refusal = $this->guard($request)) {
      return $refusal;
    }

    $series = $this->server->series();
    $wanted = $request->query->get('invoice_type');

    if (is_string($wanted) && $wanted !== '') {
      $series = array_values(array_filter(
        $series,
        static fn (array $one): bool => $one['invoice_type'] === $wanted,
      ));
    }

    return new JsonResponse([
      'data' => array_map(static fn (array $one): array => $one + [
        'description' => NULL,
        'invoice_type_label' => $one['invoice_type'],
        'invoice_type_label_en' => $one['invoice_type'],
        'branch' => ['id' => 1, 'aade_branch_code' => 0, 'name' => 'Έδρα'],
        'archived' => FALSE,
      ], $series),
    ]);
  }

  /**
   * Finds or creates a counterparty.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The customer.
   */
  public function customers(Request $request): JsonResponse {
    if ($refusal = $this->guard($request)) {
      return $refusal;
    }

    $result = $this->server->upsertCustomer($this->body($request));

    // 201 when created, 200 when answered with an existing one — the
    // distinction a client uses to know it did not duplicate anybody.
    return new JsonResponse(['data' => $result['customer']], $result['created'] ? 201 : 200);
  }

  /**
   * Creates a draft, or lists what exists.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The draft.
   */
  public function invoices(Request $request): JsonResponse {
    if ($refusal = $this->guard($request)) {
      return $refusal;
    }

    if (!$request->isMethod('POST')) {
      return new JsonResponse(['data' => array_values($this->server->drafts())]);
    }

    $body = $this->body($request);

    if (($body['series_id'] ?? NULL) === NULL || ($body['lines'] ?? []) === []) {
      return new JsonResponse([
        'error' => ['code' => 'validation_failed', 'detail' => 'The request was not valid.'],
        'problems' => ['lines' => ['A document needs at least one line.']],
      ], 422);
    }

    return new JsonResponse(['data' => $this->server->createDraft($body)], 201);
  }

  /**
   * Issues a draft, or replays what happened the first time.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param int $id
   *   The draft id.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The document.
   */
  public function issue(Request $request, int $id): JsonResponse {
    if ($refusal = $this->guard($request)) {
      return $refusal;
    }

    $before = $this->server->document($id);

    if ($before === NULL) {
      return $this->refuse('not_found', 'No such document.', 404);
    }

    $alreadyTransmitted = $before['state'] === 'transmitted';
    $document = $this->server->issue($id);

    // 200 rather than 201 on a replay: nothing was created this time. This is
    // the behaviour the whole integration rests on.
    return new JsonResponse(['data' => $document], $alreadyTransmitted ? 200 : 201);
  }

  /**
   * Pretends to send the document.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param int $id
   *   The document id.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   What was sent.
   */
  public function send(Request $request, int $id): JsonResponse {
    if ($refusal = $this->guard($request)) {
      return $refusal;
    }

    return new JsonResponse(['data' => ['sent_at' => date('c'), 'language' => 'el']], 202);
  }

  /**
   * One document.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param int $id
   *   The document id.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The document.
   */
  public function show(Request $request, int $id): JsonResponse {
    if ($refusal = $this->guard($request)) {
      return $refusal;
    }

    $document = $this->server->document($id);

    return $document === NULL
      ? $this->refuse('not_found', 'No such document.', 404)
      : new JsonResponse(['data' => $document]);
  }

  /**
   * Mints a document's public address.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param int $id
   *   The document id.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The address.
   */
  public function link(Request $request, int $id): JsonResponse {
    if ($refusal = $this->guard($request)) {
      return $refusal;
    }

    $document = $this->server->document($id);

    if ($document === NULL) {
      return $this->refuse('not_found', 'No such document.', 404);
    }

    // An unissued document has nothing to show, as the real API says.
    if ($document['state'] !== 'transmitted') {
      return $this->refuse('not_transmitted', 'Only a transmitted document has anything to show.', 409);
    }

    $url = $this->server->shareUrl($id);

    return new JsonResponse(['data' => ['url' => $url, 'pdf_url' => $url . '/pdf']]);
  }

  /**
   * A refusal in the shape the real API uses.
   *
   * @param string $code
   *   The error code.
   * @param string $detail
   *   The sentence.
   * @param int $status
   *   The HTTP status.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The refusal.
   */
  protected function refuse(string $code, string $detail, int $status): JsonResponse {
    return new JsonResponse(['error' => ['code' => $code, 'detail' => $detail]], $status);
  }

}
