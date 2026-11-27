<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Event;

use Drupal\commerce_live_data\Entity\PriceProviderInterface;
use Drupal\commerce_live_data\Provider\PriceResponse;
use Drupal\Component\EventDispatcher\Event;

/**
 * Lets modules adjust fresh price answers (rounding, surcharges, removals).
 *
 * Runs once per provider call, before the answers are cached, so a change
 * made here applies to displayed and charged prices alike.
 */
final class PriceResponseEvent extends Event {

  /**
   * Constructs a new PriceResponseEvent.
   *
   * @param \Drupal\commerce_live_data\Entity\PriceProviderInterface $provider
   *   The provider that answered.
   * @param array<string, \Drupal\commerce_live_data\Provider\PriceRequest> $requests
   *   The requests, keyed by request key.
   * @param array<string, \Drupal\commerce_live_data\Provider\PriceResponse> $responses
   *   The answers, keyed by request key.
   */
  public function __construct(
    public readonly PriceProviderInterface $provider,
    public readonly array $requests,
    protected array $responses,
  ) {}

  /**
   * Returns the answers, keyed by request key.
   *
   * @return array<string, \Drupal\commerce_live_data\Provider\PriceResponse>
   *   The answers.
   */
  public function getResponses(): array {
    return $this->responses;
  }

  /**
   * Replaces the answer for one request key.
   */
  public function setResponse(string $key, PriceResponse $response): void {
    if (isset($this->requests[$key])) {
      $this->responses[$key] = $response;
    }
  }

}
