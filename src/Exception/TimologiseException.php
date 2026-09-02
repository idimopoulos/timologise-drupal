<?php

declare(strict_types=1);

namespace Drupal\timologise\Exception;

/**
 * Thrown when timologise.online refuses or cannot answer.
 *
 * Carries the API's own error code, because the caller's next move depends on
 * it: a document already transmitted is not a failure, one still transmitting
 * wants a retry later, and a validation problem wants a person.
 */
class TimologiseException extends \RuntimeException {

  /**
   * Constructs the exception.
   *
   * @param string $message
   *   What went wrong, in the API's words where there is one.
   * @param string $errorCode
   *   The API error code, which decides the caller's next move.
   * @param int $status
   *   The HTTP status the refusal came back with.
   * @param array $context
   *   Whatever else the refusal carried, such as the document itself.
   */
  public function __construct(
    string $message,
    protected string $errorCode = 'unknown',
    protected int $status = 0,
    protected array $context = [],
  ) {
    parent::__construct($message);
  }

  /**
   * The API error code, which decides the caller's next move.
   */
  public function getErrorCode(): string {
    return $this->errorCode;
  }

  /**
   * The HTTP status the refusal came back with.
   */
  public function getStatus(): int {
    return $this->status;
  }

  /**
   * Whatever else the refusal carried.
   *
   * @return array
   *   The refusal context.
   */
  public function getContext(): array {
    return $this->context;
  }

  /**
   * Whether trying the same call again could plausibly succeed.
   *
   * A document mid-transmission is the case this exists for: the number is
   * spent, AADE has not answered, and the only correct action is to wait.
   */
  public function isRetryable(): bool {
    return in_array($this->errorCode, ['issue_in_progress', 'send_failed'], TRUE)
      || $this->status >= 500;
  }

}
