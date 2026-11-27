<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Entity;

use Drupal\Core\Config\Entity\ConfigEntityInterface;

/**
 * A location (warehouse, branch, store) that availability is reported for.
 *
 * Used only when Commerce Stock locations are not the location source.
 */
interface LocationInterface extends ConfigEntityInterface {

  /**
   * {@inheritdoc}
   */
  public function id(): ?string;

  /**
   * Returns the code the availability provider uses for this location.
   */
  public function getCode(): string;

  /**
   * Sets the provider's code for this location.
   */
  public function setCode(string $code): static;

  /**
   * Returns the weight; lower weights are listed first.
   */
  public function getWeight(): int;

  /**
   * Sets the weight.
   */
  public function setWeight(int $weight): static;

}
