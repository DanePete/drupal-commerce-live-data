<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data;

/**
 * A location as shown next to live availability.
 *
 * Built from a Commerce Stock location or a live data location entity, so
 * the rest of the module does not care which one the site uses.
 */
final class LiveLocation {

  /**
   * Constructs a new LiveLocation.
   *
   * @param string $code
   *   The code the availability provider uses.
   * @param string $label
   *   The label shown to customers.
   * @param int $weight
   *   The sort weight.
   */
  public function __construct(
    public readonly string $code,
    public readonly string $label,
    public readonly int $weight = 0,
  ) {}

}
