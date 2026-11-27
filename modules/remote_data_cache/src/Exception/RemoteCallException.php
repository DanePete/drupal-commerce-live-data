<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache\Exception;

use Drupal\remote_data_cache\FailureReason;

/**
 * Thrown when a remote call fails.
 *
 * Messages are written to the log, so they must describe the failure without
 * customer data: never put a customer key, a request body or a response body
 * in one.
 */
final class RemoteCallException extends \RuntimeException {

  /**
   * Constructs a new RemoteCallException.
   *
   * @param \Drupal\remote_data_cache\FailureReason $reason
   *   The failure category.
   * @param string $message
   *   A log-safe description.
   * @param int|null $httpStatus
   *   The HTTP status code, when the failure came from an HTTP response.
   * @param \Throwable|null $previous
   *   The underlying exception.
   */
  public function __construct(
    public readonly FailureReason $reason,
    string $message,
    public readonly ?int $httpStatus = NULL,
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct($message, 0, $previous);
  }

  /**
   * Creates an exception for a call that ran out of time.
   */
  public static function timeout(string $message, ?\Throwable $previous = NULL): self {
    return new self(FailureReason::Timeout, $message, NULL, $previous);
  }

  /**
   * Creates an exception for a call that could not connect.
   */
  public static function connection(string $message, ?\Throwable $previous = NULL): self {
    return new self(FailureReason::Connection, $message, NULL, $previous);
  }

  /**
   * Creates an exception for an HTTP error status.
   */
  public static function httpStatus(int $status): self {
    return new self(FailureReason::HttpStatus, sprintf('The remote system answered with HTTP status %d.', $status), $status);
  }

  /**
   * Creates an exception for a response that broke the contract.
   */
  public static function invalidResponse(string $message, ?\Throwable $previous = NULL): self {
    return new self(FailureReason::InvalidResponse, $message, NULL, $previous);
  }

  /**
   * Creates an exception for a source that is not configured correctly.
   */
  public static function configuration(string $message, ?\Throwable $previous = NULL): self {
    return new self(FailureReason::Configuration, $message, NULL, $previous);
  }

}
