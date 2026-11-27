<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Event;

use Drupal\commerce_live_data\ProviderKind;
use Drupal\Component\EventDispatcher\Event;

/**
 * Lets modules adapt the reference HTTP providers' request to an ERP.
 *
 * Change the body shape or add headers here instead of writing a plugin.
 * The URL cannot be changed: it was checked by the SSRF guard.
 */
final class HttpRequestEvent extends Event {

  /**
   * Constructs a new HttpRequestEvent.
   *
   * @param \Drupal\commerce_live_data\ProviderKind $kind
   *   Price or availability.
   * @param string $providerId
   *   The provider config entity ID.
   * @param array<string, mixed> $body
   *   The JSON body, as an array.
   * @param array<string, string> $headers
   *   Extra request headers.
   */
  public function __construct(
    public readonly ProviderKind $kind,
    public readonly string $providerId,
    protected array $body,
    protected array $headers = [],
  ) {}

  /**
   * Returns the JSON body.
   *
   * @return array<string, mixed>
   *   The body.
   */
  public function getBody(): array {
    return $this->body;
  }

  /**
   * Replaces the JSON body.
   *
   * @param array<string, mixed> $body
   *   The body.
   */
  public function setBody(array $body): void {
    $this->body = $body;
  }

  /**
   * Returns the extra request headers.
   *
   * @return array<string, string>
   *   The headers.
   */
  public function getHeaders(): array {
    return $this->headers;
  }

  /**
   * Sets an extra request header.
   *
   * Authentication headers from the Key module cannot be overridden here.
   */
  public function setHeader(string $name, string $value): void {
    $this->headers[$name] = $value;
  }

}
