<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Entity;

use Drupal\commerce_live_data\Plugin\Commerce\LiveAvailabilityProvider\LiveAvailabilityProviderInterface;

/**
 * A configured live availability provider.
 */
interface AvailabilityProviderInterface extends ProviderInterface {

  /**
   * {@inheritdoc}
   */
  public function getPlugin(): LiveAvailabilityProviderInterface;

  /**
   * Whether add to cart is refused above the live available quantity.
   *
   * Enforcement uses Commerce's availability checkers. A provider failure
   * never blocks a purchase.
   */
  public function enforcesAvailability(): bool;

  /**
   * Sets whether availability is enforced.
   */
  public function setEnforcesAvailability(bool $enforce): static;

}
