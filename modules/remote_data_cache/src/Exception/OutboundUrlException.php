<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache\Exception;

/**
 * Thrown when an outbound URL is refused by the SSRF guard.
 */
final class OutboundUrlException extends \RuntimeException {

  /**
   * The exception code for a host name that does not resolve.
   *
   * Forms treat it as a warning: DNS can be briefly unavailable, while every
   * other refusal is a configuration error.
   */
  public const int UNRESOLVABLE = 1;

}
