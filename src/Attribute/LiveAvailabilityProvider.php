<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines a live availability provider plugin.
 *
 * Plugins live in the Plugin\Commerce\LiveAvailabilityProvider namespace
 * and implement LiveAvailabilityProviderInterface from that namespace.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class LiveAvailabilityProvider extends Plugin {

  /**
   * Constructs a LiveAvailabilityProvider attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The human-readable name.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $description
   *   A short description shown when choosing a provider.
   * @param class-string|null $deriver
   *   The deriver class, if any.
   */
  public function __construct(
    public readonly string $id,
    public readonly TranslatableMarkup $label,
    public readonly ?TranslatableMarkup $description = NULL,
    public readonly ?string $deriver = NULL,
  ) {}

}
