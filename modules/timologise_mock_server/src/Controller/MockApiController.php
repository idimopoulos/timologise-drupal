<?php

declare(strict_types=1);

namespace Drupal\timologise_mock_server\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\timologise_mock_server\Service\MockServer;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers the API's routes, and the fake's control routes, from the fake.
 *
 * Every route lands here and is handed to the shared fake whole -- method,
 * path, query, headers, body -- so what it answers, and in what shape, is the
 * library's, held to the API's spec.
 */
class MockApiController extends ControllerBase {

  /**
   * Constructs the controller.
   *
   * @param \Drupal\timologise_mock_server\Service\MockServer $server
   *   The mock.
   */
  public function __construct(protected MockServer $server) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('timologise_mock_server.server'));
  }

  /**
   * Answers an API call.
   */
  public function answer(Request $request): Response {
    if (!$this->server->isStarted()) {
      return new Response('{"error":{"code":"invalid_token","detail":"The mock has not been started."}}', 401, ['Content-Type' => 'application/json']);
    }

    return $this->handle($request, $request->getPathInfo());
  }

  /**
   * Answers a control call (/timologise-mock/_fake/...).
   */
  public function control(Request $request): Response {
    $path = $request->getPathInfo();

    return $this->handle($request, (string) substr($path, (int) strpos($path, '/_fake/')));
  }

  /**
   * Hands a request to the fake and turns its answer into a response.
   */
  protected function handle(Request $request, string $path): Response {
    $headers = [];

    foreach ($request->headers->all() as $name => $values) {
      $headers[(string) $name] = implode(', ', array_map('strval', (array) $values));
    }

    $body = $request->getContent();

    [$status, $answer_headers, $answer] = $this->server->api()->handle(
      $request->getMethod(),
      $path,
      $request->query->all(),
      $headers,
      $body === '' ? NULL : $body,
    );

    if ($status === 0) {
      // Unreachable: what a proxy in front of a dead instance answers.
      return new Response('<html><body><h1>502 Bad Gateway</h1></body></html>', 502, ['Content-Type' => 'text/html']);
    }

    return new Response($answer, $status, $answer_headers);
  }

}
