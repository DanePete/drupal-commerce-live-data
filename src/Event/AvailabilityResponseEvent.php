<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Event;

use Drupal\commerce_live_data\Entity\AvailabilityProviderInterface;
use Drupal\commerce_live_data\Provider\AvailabilityResponse;
use Drupal\Component\EventDispatcher\Event;

/**
 * Lets modules adjust fresh availability answers before they are cached.
 */
final class AvailabilityResponseEvent extends Event {

  /**
   * Constructs a new AvailabilityResponseEvent.
   *
   * @param \Drupal\commerce_live_data\Entity\AvailabilityProviderInterface $provider
   *   The provider that answered.
   * @param array<string, \Drupal\commerce_live_data\Provider\AvailabilityRequest> $requests
   *   The requests, keyed by request key.
   * @param array<string, \Drupal\commerce_live_data\Provider\AvailabilityResponse> $responses
   *   The answers, keyed by request key.
   */
  public function __construct(
    public readonly AvailabilityProviderInterface $provider,
    public readonly array $requests,
    protected array $responses,
  ) {}

  /**
   * Returns the answers, keyed by request key.
   *
   * @return array<string, \Drupal\commerce_live_data\Provider\AvailabilityResponse>
   *   The answers.
   */
  public function getResponses(): array {
    return $this->responses;
  }

  /**
   * Replaces the answer for one request key.
   */
  public function setResponse(string $key, AvailabilityResponse $response): void {
    if (isset($this->requests[$key])) {
      $this->responses[$key] = $response;
    }
  }

}
