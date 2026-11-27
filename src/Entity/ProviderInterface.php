<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Entity;

use Drupal\commerce_live_data\Plugin\Commerce\LiveProviderPluginInterface;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\EntityWithPluginCollectionInterface;
use Drupal\remote_data_cache\RemoteSourceInterface;

/**
 * A configured live data provider: a plugin plus its resilience policy.
 *
 * Each provider is one remote source for the remote data component, which
 * keys its breaker, health record, statistics and refresh locks on the
 * source key ("price:ID" or "availability:ID").
 */
interface ProviderInterface extends ConfigEntityInterface, EntityWithPluginCollectionInterface, RemoteSourceInterface {

  /**
   * {@inheritdoc}
   */
  public function id(): ?string;

  /**
   * Returns the kind of data this provider supplies.
   */
  public function getKind(): ProviderKind;

  /**
   * Returns the plugin ID.
   */
  public function getPluginId(): ?string;

  /**
   * Sets the plugin ID and resets the plugin configuration.
   */
  public function setPluginId(string $plugin_id): static;

  /**
   * Whether the plugin ID names an existing plugin.
   *
   * A provider whose plugin's module was removed must not be called.
   */
  public function hasValidPlugin(): bool;

  /**
   * Returns the plugin, configured.
   */
  public function getPlugin(): LiveProviderPluginInterface;

  /**
   * Returns the plugin configuration.
   *
   * @return array<string, mixed>
   *   The configuration.
   */
  public function getPluginConfiguration(): array;

  /**
   * Sets the plugin configuration.
   *
   * @param array<string, mixed> $configuration
   *   The configuration.
   */
  public function setPluginConfiguration(array $configuration): static;

  /**
   * Returns the weight; lower weights are tried first.
   */
  public function getWeight(): int;

  /**
   * Sets the weight.
   */
  public function setWeight(int $weight): static;

  /**
   * Returns the product variation types this provider covers.
   *
   * @return string[]
   *   Variation type IDs; empty means every type.
   */
  public function getVariationTypes(): array;

  /**
   * Sets the product variation types this provider covers.
   *
   * @param string[] $variation_types
   *   Variation type IDs; empty means every type.
   */
  public function setVariationTypes(array $variation_types): static;

  /**
   * Whether this provider covers the given variation.
   */
  public function appliesTo(ProductVariationInterface $variation): bool;

  /**
   * Whether the data differs between customers.
   *
   * When FALSE, the customer is not sent to the provider and one cached
   * answer serves every customer.
   */
  public function variesByCustomer(): bool;

  /**
   * Sets whether the data differs between customers.
   */
  public function setVariesByCustomer(bool $varies): static;

  /**
   * Returns the cache lifetime of a positive answer, in seconds.
   *
   * For prices: a price was found. For availability: something is in stock.
   */
  public function getPositiveTtl(): int;

  /**
   * Returns the cache lifetime of a negative answer, in seconds.
   *
   * For prices: no price exists. For availability: nothing is in stock, or
   * the item is unknown.
   */
  public function getNegativeTtl(): int;

  /**
   * Sets both cache lifetimes, in seconds (0 disables caching).
   */
  public function setCacheLifetimes(int $positive, int $negative): static;

  /**
   * Returns how long a stale answer may be shown while it is refreshed.
   *
   * In seconds past its cache lifetime. Display lookups only: the stale
   * answer is shown once more and refreshed after the response is sent, so
   * no visitor waits for the provider. 0 turns it off.
   */
  public function getStaleWhileRevalidate(): int;

  /**
   * Returns how long a stale answer may be shown when the provider fails.
   *
   * In seconds past its cache lifetime. Display lookups only; carts and
   * orders never use it. 0 turns it off.
   */
  public function getStaleIfError(): int;

  /**
   * Sets both stale windows, in seconds (0 turns each off).
   */
  public function setStaleWindows(int $while_revalidate, int $if_error): static;

  /**
   * Sets the circuit breaker policy.
   */
  public function setCircuitPolicy(int $threshold, int $cooldown): static;

  /**
   * Sets the slow-call threshold and the per-request budget, in ms.
   */
  public function setCallLimits(int $slow_ms, int $budget_ms): static;

}
