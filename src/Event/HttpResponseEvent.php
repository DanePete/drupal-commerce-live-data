<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Event;

use Drupal\commerce_live_data\ProviderKind;
use Drupal\Component\EventDispatcher\Event;

/**
 * Lets modules map an ERP's JSON response onto the documented contract.
 *
 * The data is validated against the contract after this event, so a
 * subscriber cannot smuggle malformed values past the checks.
 */
final class HttpResponseEvent extends Event {

  /**
   * Constructs a new HttpResponseEvent.
   *
   * @param \Drupal\commerce_live_data\ProviderKind $kind
   *   Price or availability.
   * @param string $providerId
   *   The provider config entity ID.
   * @param array<mixed> $data
   *   The decoded JSON response.
   */
  public function __construct(
    public readonly ProviderKind $kind,
    public readonly string $providerId,
    protected array $data,
  ) {}

  /**
   * Returns the decoded response.
   *
   * @return array<mixed>
   *   The data.
   */
  public function getData(): array {
    return $this->data;
  }

  /**
   * Replaces the decoded response.
   *
   * @param array<mixed> $data
   *   The data, in the documented contract's shape.
   */
  public function setData(array $data): void {
    $this->data = $data;
  }

}
