<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Entity;

use Drupal\commerce_live_data\Plugin\Commerce\LiveProviderPluginInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_product\Entity\ProductVariationTypeInterface;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Plugin\DefaultSingleLazyPluginCollection;

/**
 * Shared implementation of price and availability provider entities.
 */
abstract class ProviderBase extends ConfigEntityBase implements ProviderInterface {

  /**
   * The machine name.
   */
  protected ?string $id = NULL;

  /**
   * The label.
   */
  protected ?string $label = NULL;

  /**
   * The weight.
   */
  protected int $weight = 0;

  /**
   * The plugin ID.
   */
  protected ?string $plugin = NULL;

  /**
   * The plugin configuration.
   *
   * @var array<string, mixed>
   */
  protected array $configuration = [];

  /**
   * The variation types covered; empty means all.
   *
   * @var string[]
   */
  protected array $variation_types = [];

  /**
   * Whether the data differs between customers.
   */
  protected bool $varies_by_customer = TRUE;

  /**
   * The cache lifetimes, keyed "positive" and "negative", in seconds.
   *
   * @var array{positive?: int, negative?: int}
   */
  protected array $ttl = [];

  /**
   * The stale windows, keyed "while_revalidate" and "if_error", in seconds.
   *
   * @var array{while_revalidate?: int, if_error?: int}
   */
  protected array $stale = [];

  /**
   * The circuit breaker policy, keyed "threshold" and "cooldown".
   *
   * @var array{threshold?: int, cooldown?: int, slow_ms?: int, budget_ms?: int}
   */
  protected array $circuit = [];

  /**
   * The lazy plugin collection.
   */
  protected ?DefaultSingleLazyPluginCollection $pluginCollection = NULL;

  /**
   * Returns the plugin manager for this kind of provider.
   */
  abstract protected function getPluginManager(): PluginManagerInterface;

  /**
   * Returns the default cache lifetimes for this kind.
   *
   * @return array{positive: int, negative: int}
   *   The defaults, in seconds.
   */
  abstract protected function defaultTtl(): array;

  /**
   * Returns the default stale windows for this kind.
   *
   * @return array{while_revalidate: int, if_error: int}
   *   The defaults, in seconds.
   */
  abstract protected function defaultStale(): array;

  /**
   * {@inheritdoc}
   */
  public function id(): ?string {
    return $this->id;
  }

  /**
   * {@inheritdoc}
   */
  public function getPluginId(): ?string {
    return $this->plugin;
  }

  /**
   * {@inheritdoc}
   */
  public function setPluginId(string $plugin_id): static {
    $this->plugin = $plugin_id;
    $this->configuration = [];
    $this->pluginCollection = NULL;
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function hasValidPlugin(): bool {
    return $this->plugin !== NULL && $this->getPluginManager()->hasDefinition($this->plugin);
  }

  /**
   * {@inheritdoc}
   */
  public function getPlugin(): LiveProviderPluginInterface {
    $plugin = $this->getPluginCollection()->get((string) $this->plugin);
    assert($plugin instanceof LiveProviderPluginInterface);
    $plugin->setProviderId((string) $this->id);
    return $plugin;
  }

  /**
   * {@inheritdoc}
   */
  public function getPluginConfiguration(): array {
    return $this->configuration;
  }

  /**
   * {@inheritdoc}
   */
  public function setPluginConfiguration(array $configuration): static {
    $this->configuration = $configuration;
    $this->getPluginCollection()->setConfiguration($configuration);
    return $this;
  }

  /**
   * Returns the lazy plugin collection.
   */
  protected function getPluginCollection(): DefaultSingleLazyPluginCollection {
    if ($this->pluginCollection === NULL) {
      $this->pluginCollection = new DefaultSingleLazyPluginCollection($this->getPluginManager(), (string) $this->plugin, $this->configuration);
    }
    return $this->pluginCollection;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, \Drupal\Core\Plugin\DefaultSingleLazyPluginCollection>
   *   The plugin collections, keyed by the property holding their config.
   */
  public function getPluginCollections(): array {
    // A provider whose plugin vanished (its module removed outside config
    // sync) must still load and save, so it can be fixed or deleted.
    return $this->hasValidPlugin() ? ['configuration' => $this->getPluginCollection()] : [];
  }

  /**
   * {@inheritdoc}
   */
  public function getWeight(): int {
    return $this->weight;
  }

  /**
   * {@inheritdoc}
   */
  public function setWeight(int $weight): static {
    $this->weight = $weight;
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getVariationTypes(): array {
    return array_values($this->variation_types);
  }

  /**
   * {@inheritdoc}
   */
  public function setVariationTypes(array $variation_types): static {
    $variation_types = array_values(array_unique(array_filter(array_map('strval', $variation_types))));
    sort($variation_types);
    $this->variation_types = $variation_types;
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function appliesTo(ProductVariationInterface $variation): bool {
    return $this->variation_types === [] || in_array($variation->bundle(), $this->variation_types, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function variesByCustomer(): bool {
    return $this->varies_by_customer;
  }

  /**
   * {@inheritdoc}
   */
  public function setVariesByCustomer(bool $varies): static {
    $this->varies_by_customer = $varies;
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getPositiveTtl(): int {
    return (int) ($this->ttl['positive'] ?? $this->defaultTtl()['positive']);
  }

  /**
   * {@inheritdoc}
   */
  public function getNegativeTtl(): int {
    return (int) ($this->ttl['negative'] ?? $this->defaultTtl()['negative']);
  }

  /**
   * {@inheritdoc}
   */
  public function setCacheLifetimes(int $positive, int $negative): static {
    $this->ttl = ['positive' => max(0, $positive), 'negative' => max(0, $negative)];
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getStaleWhileRevalidate(): int {
    return max(0, (int) ($this->stale['while_revalidate'] ?? $this->defaultStale()['while_revalidate']));
  }

  /**
   * {@inheritdoc}
   */
  public function getStaleIfError(): int {
    return max(0, (int) ($this->stale['if_error'] ?? $this->defaultStale()['if_error']));
  }

  /**
   * {@inheritdoc}
   */
  public function setStaleWindows(int $while_revalidate, int $if_error): static {
    $this->stale = ['while_revalidate' => max(0, $while_revalidate), 'if_error' => max(0, $if_error)];
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getCircuitThreshold(): int {
    return max(1, (int) ($this->circuit['threshold'] ?? 5));
  }

  /**
   * {@inheritdoc}
   */
  public function getCircuitCooldown(): int {
    return max(1, (int) ($this->circuit['cooldown'] ?? 30));
  }

  /**
   * {@inheritdoc}
   */
  public function setCircuitPolicy(int $threshold, int $cooldown): static {
    $this->circuit['threshold'] = max(1, $threshold);
    $this->circuit['cooldown'] = max(1, $cooldown);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getSlowCallThreshold(): int {
    return min(10000, max(0, (int) ($this->circuit['slow_ms'] ?? 0)));
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestBudget(): int {
    return min(60000, max(100, (int) ($this->circuit['budget_ms'] ?? 5000)));
  }

  /**
   * {@inheritdoc}
   */
  public function setCallLimits(int $slow_ms, int $budget_ms): static {
    $this->circuit['slow_ms'] = min(10000, max(0, $slow_ms));
    $this->circuit['budget_ms'] = min(60000, max(100, $budget_ms));
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getSourceKey(): string {
    return $this->getKind()->value . ':' . $this->id();
  }

  /**
   * {@inheritdoc}
   */
  public function getSourceLabel(): string {
    return (string) ($this->label() ?? $this->id());
  }

  /**
   * {@inheritdoc}
   */
  public function preSave(EntityStorageInterface $storage): void {
    // Fill in defaults so exported config always states the full policy.
    $this->ttl = ['positive' => $this->getPositiveTtl(), 'negative' => $this->getNegativeTtl()];
    $this->stale = ['while_revalidate' => $this->getStaleWhileRevalidate(), 'if_error' => $this->getStaleIfError()];
    $this->circuit = [
      'threshold' => $this->getCircuitThreshold(),
      'cooldown' => $this->getCircuitCooldown(),
      'slow_ms' => $this->getSlowCallThreshold(),
      'budget_ms' => $this->getRequestBudget(),
    ];
    $this->setVariationTypes($this->variation_types);
    parent::preSave($storage);
  }

  /**
   * {@inheritdoc}
   */
  public function postSave(EntityStorageInterface $storage, $update = TRUE): void {
    parent::postSave($storage, $update);
    // The repository keeps loaded providers for the rest of the request.
    \Drupal::service('commerce_live_data.provider_repository')->reset();
  }

  /**
   * {@inheritdoc}
   *
   * Removes the breaker, health and statistics state of deleted providers,
   * so a later provider with the same machine name starts clean.
   *
   * @param \Drupal\Core\Entity\EntityStorageInterface $storage
   *   The storage.
   * @param \Drupal\Core\Entity\EntityInterface[] $entities
   *   The deleted providers.
   */
  public static function postDelete(EntityStorageInterface $storage, array $entities): void {
    parent::postDelete($storage, $entities);
    $container = \Drupal::getContainer();
    foreach ($entities as $entity) {
      if ($entity instanceof ProviderInterface) {
        $key = $entity->getSourceKey();
        $container->get('remote_data_cache.circuit_breaker')->delete($key);
        $container->get('remote_data_cache.health')->delete($key);
        $container->get('remote_data_cache.statistics')->deleteSource($key);
      }
    }
    $container->get('commerce_live_data.provider_repository')->reset();
  }

  /**
   * {@inheritdoc}
   */
  public function calculateDependencies(): static {
    parent::calculateDependencies();
    if ($this->variation_types !== []) {
      $types = $this->entityTypeManager()->getStorage('commerce_product_variation_type')->loadMultiple($this->variation_types);
      foreach ($types as $type) {
        $this->addDependency('config', $type->getConfigDependencyName());
      }
    }
    return $this;
  }

  /**
   * {@inheritdoc}
   *
   * Deleting a covered variation type, or a Key the plugin uses, must not
   * delete the provider, and must not silently widen it either. The reference
   * is dropped and the provider is disabled until an administrator reviews it.
   *
   * @param array<string, mixed[]> $dependencies
   *   The dependencies being removed, keyed by type.
   */
  public function onDependencyRemoval(array $dependencies): bool {
    $changed = parent::onDependencyRemoval($dependencies);
    $removed_types = [];
    foreach ($dependencies['config'] ?? [] as $dependency) {
      if ($dependency instanceof ProductVariationTypeInterface) {
        $removed_types[] = $dependency->id();
      }
    }
    if ($removed_types !== [] && array_intersect($this->variation_types, $removed_types) !== []) {
      $this->setVariationTypes(array_diff($this->variation_types, $removed_types));
      if ($this->variation_types === []) {
        // An empty list means "all types"; disable rather than widen.
        $this->setStatus(FALSE);
      }
      $changed = TRUE;
    }
    if ($this->plugin && $this->getPluginManager()->hasDefinition($this->plugin)) {
      $plugin = $this->getPlugin();
      if ($plugin->onDependencyRemoval($dependencies)) {
        $this->configuration = $plugin->getConfiguration();
        $this->setStatus(FALSE);
        $changed = TRUE;
      }
    }
    return $changed;
  }

  /**
   * {@inheritdoc}
   *
   * Providers are tried in weight order, then by label.
   */
  public static function sort(ConfigEntityInterface $a, ConfigEntityInterface $b): int {
    $a_weight = $a instanceof ProviderInterface ? $a->getWeight() : 0;
    $b_weight = $b instanceof ProviderInterface ? $b->getWeight() : 0;
    return [$a_weight, (string) $a->label()] <=> [$b_weight, (string) $b->label()];
  }

}
