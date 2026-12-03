<?php

declare(strict_types=1);

namespace Drupal\timologise\Service;

use Drupal\Core\Http\ClientFactory as HttpClientFactory;
use Drupal\key\KeyRepositoryInterface;
use Drupal\timologise\Entity\TimologiseInstance;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Client\ClientInterface;
use TimologiseOnline\Client\ErrorCode;
use TimologiseOnline\Client\TimologiseClient;
use TimologiseOnline\Client\TimologiseException;

/**
 * Builds the library's client for one business.
 *
 * HTTP is Drupal's own Guzzle (PSR-18), with the site's proxy settings and
 * the business's timeout; Guzzle's HttpFactory is the PSR-17 side. The token
 * is read from the key module when a client is built and handed over, so it
 * lives in memory for one request and is never written to configuration,
 * cached or logged.
 */
class ClientFactory {

  public function __construct(
    protected HttpClientFactory $httpClientFactory,
    protected KeyRepositoryInterface $keyRepository,
  ) {}

  /**
   * A client that speaks for one business.
   *
   * @throws \TimologiseOnline\Client\TimologiseException
   *   (not_configured) when the key is missing.
   */
  public function forInstance(TimologiseInstance $instance): TimologiseClient {
    $factory = new HttpFactory();

    return new TimologiseClient(
      $instance->getBaseUrl(),
      $this->token($instance),
      $this->httpFor($instance),
      $factory,
      $factory,
      'timologise-drupal',
    );
  }

  /**
   * The PSR-18 client the library talks through.
   */
  protected function httpFor(TimologiseInstance $instance): ClientInterface {
    return $this->httpClientFactory->fromOptions(['timeout' => $instance->getTimeout()]);
  }

  /**
   * The token behind the configured key.
   *
   * A key that has been deleted or renamed leaves the business pointing at
   * nothing. Said plainly here rather than sent as an empty token, which would
   * come back as an unexplained 401.
   */
  protected function token(TimologiseInstance $instance): string {
    $keyId = $instance->getKeyId();
    $key = $keyId === '' ? NULL : $this->keyRepository->getKey($keyId);
    $token = $key === NULL ? '' : (string) $key->getKeyValue();

    if ($token === '') {
      throw new TimologiseException(
        sprintf('No API key is configured for %s (key "%s").', $instance->label(), $keyId),
        ErrorCode::NotConfigured->value,
      );
    }

    return $token;
  }

}
