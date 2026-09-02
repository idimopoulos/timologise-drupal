<?php

declare(strict_types=1);

namespace Drupal\timologise\Service;

use Drupal\key\KeyRepositoryInterface;
use Drupal\timologise\Client\TimologiseClient;
use Drupal\timologise\Entity\TimologiseInstance;
use Drupal\timologise\Exception\TimologiseException;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Builds a client for one business.
 *
 * The token is fetched from the key module at the moment it is needed and
 * handed to the client, so it lives in memory for one request and is never
 * written to configuration, cached, or logged.
 */
class ClientFactory {

  public function __construct(
    protected ClientInterface $httpClient,
    protected KeyRepositoryInterface $keyRepository,
    protected LoggerInterface $logger,
  ) {}

  /**
   * A client that speaks for one business.
   */
  public function forInstance(TimologiseInstance $instance): TimologiseClient {
    return new TimologiseClient(
      $this->httpClient,
      $this->logger,
      $instance->getBaseUrl(),
      $this->token($instance),
      $instance->getTimeout(),
    );
  }

  /**
   * The token behind the configured key.
   *
   * A key that has been deleted or renamed leaves the instance pointing at
   * nothing. Said plainly here rather than allowed through as an empty token,
   * which would surface later as an unexplained 401 from the API.
   */
  protected function token(TimologiseInstance $instance): string {
    $keyId = $instance->getKeyId();

    if ($keyId === '') {
      return '';
    }

    $key = $this->keyRepository->getKey($keyId);

    if ($key === NULL) {
      throw new TimologiseException(
        sprintf('The key [%s] configured for %s no longer exists.', $keyId, $instance->label()),
        'not_configured',
      );
    }

    return (string) $key->getKeyValue();
  }

}
