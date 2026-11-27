<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data;

use Drupal\commerce_live_data\Entity\AvailabilityProviderInterface;
use Drupal\commerce_live_data\Entity\PriceProviderInterface;
use Drupal\commerce_live_data\Entity\ProviderInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Finds the provider that covers a product variation.
 */
final class ProviderRepository {

  /**
   * Enabled providers in weight order, keyed by kind.
   *
   * @var array<string, \Drupal\commerce_live_data\Entity\ProviderInterface[]>
   */
  protected array $enabled = [];

  /**
   * Constructs a new ProviderRepository.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Returns the enabled providers of a kind, in the order they are tried.
   *
   * @return \Drupal\commerce_live_data\Entity\ProviderInterface[]
   *   The providers, keyed by ID.
   */
  public function getEnabledProviders(ProviderKind $kind): array {
    if (!isset($this->enabled[$kind->value])) {
      $providers = $this->entityTypeManager->getStorage($kind->entityTypeId())->loadByProperties(['status' => TRUE]);
      $providers = array_filter($providers, static fn ($provider): bool => $provider instanceof ProviderInterface && $provider->hasValidPlugin());
      uasort($providers, [self::class, 'compare']);
      $this->enabled[$kind->value] = $providers;
    }
    return $this->enabled[$kind->value];
  }

  /**
   * Returns every provider of a kind, enabled or not, in weight order.
   *
   * @return \Drupal\commerce_live_data\Entity\ProviderInterface[]
   *   The providers, keyed by ID.
   */
  public function getAllProviders(ProviderKind $kind): array {
    $providers = array_filter($this->entityTypeManager->getStorage($kind->entityTypeId())->loadMultiple(), static fn ($provider): bool => $provider instanceof ProviderInterface);
    uasort($providers, [self::class, 'compare']);
    return $providers;
  }

  /**
   * Orders providers by weight, then label.
   */
  public static function compare(ProviderInterface $a, ProviderInterface $b): int {
    return [$a->getWeight(), (string) $a->label()] <=> [$b->getWeight(), (string) $b->label()];
  }

  /**
   * Returns the first enabled price provider covering a variation.
   */
  public function getPriceProvider(ProductVariationInterface $variation): ?PriceProviderInterface {
    foreach ($this->getEnabledProviders(ProviderKind::Price) as $provider) {
      if ($provider instanceof PriceProviderInterface && $provider->appliesTo($variation)) {
        return $provider;
      }
    }
    return NULL;
  }

  /**
   * Returns the first enabled availability provider covering a variation.
   */
  public function getAvailabilityProvider(ProductVariationInterface $variation): ?AvailabilityProviderInterface {
    foreach ($this->getEnabledProviders(ProviderKind::Availability) as $provider) {
      if ($provider instanceof AvailabilityProviderInterface && $provider->appliesTo($variation)) {
        return $provider;
      }
    }
    return NULL;
  }

  /**
   * Returns the cache tags invalidated when any provider of a kind changes.
   *
   * Renders that decided "no provider applies" must carry these, so adding
   * a provider takes effect without a cache clear.
   *
   * @return string[]
   *   The cache tags.
   */
  public function getListCacheTags(ProviderKind $kind): array {
    return $this->entityTypeManager->getDefinition($kind->entityTypeId())->getListCacheTags();
  }

  /**
   * Forgets the providers loaded in this process.
   */
  public function reset(): void {
    $this->enabled = [];
  }

}
