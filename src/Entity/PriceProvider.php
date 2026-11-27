<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Entity;

use Drupal\commerce_live_data\Form\CircuitResetForm;
use Drupal\commerce_live_data\Form\ProviderForm;
use Drupal\commerce_live_data\Form\ProviderTestForm;
use Drupal\commerce_live_data\Plugin\Commerce\LivePriceProvider\LivePriceProviderInterface;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_live_data\ProviderListBuilder;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Config\Entity\ConfigEntityStorage;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\Entity\EntityDeleteForm;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines the live price provider config entity.
 */
#[ConfigEntityType(
  id: 'commerce_live_price_provider',
  label: new TranslatableMarkup('Live price provider'),
  label_collection: new TranslatableMarkup('Live price providers'),
  label_singular: new TranslatableMarkup('live price provider'),
  label_plural: new TranslatableMarkup('live price providers'),
  config_prefix: 'price_provider',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'status' => 'status',
    'weight' => 'weight',
  ],
  handlers: [
    'storage' => ConfigEntityStorage::class,
    'list_builder' => ProviderListBuilder::class,
    'form' => [
      'add' => ProviderForm::class,
      'edit' => ProviderForm::class,
      'delete' => EntityDeleteForm::class,
      'reset-circuit' => CircuitResetForm::class,
      'test' => ProviderTestForm::class,
    ],
    'route_provider' => [
      'html' => AdminHtmlRouteProvider::class,
    ],
  ],
  links: [
    'collection' => '/admin/commerce/config/live-data/price-providers',
    'add-form' => '/admin/commerce/config/live-data/price-providers/add',
    'edit-form' => '/admin/commerce/config/live-data/price-providers/{commerce_live_price_provider}',
    'delete-form' => '/admin/commerce/config/live-data/price-providers/{commerce_live_price_provider}/delete',
    'reset-circuit-form' => '/admin/commerce/config/live-data/price-providers/{commerce_live_price_provider}/reset-circuit',
    'test-form' => '/admin/commerce/config/live-data/price-providers/{commerce_live_price_provider}/test',
  ],
  admin_permission: 'administer commerce live data',
  label_count: [
    'singular' => '@count live price provider',
    'plural' => '@count live price providers',
  ],
  config_export: [
    'id',
    'label',
    'weight',
    'plugin',
    'configuration',
    'variation_types',
    'varies_by_customer',
    'ttl',
    'stale',
    'circuit',
    'transaction',
    'answers',
  ],
)]
class PriceProvider extends ProviderBase implements PriceProviderInterface {

  /**
   * The transaction policy.
   *
   * @var array{failure_policy?: string, keep_last_max_age?: int, reuse_window?: int, placement_max_age?: int, block_checkout?: bool}
   */
  protected array $transaction = [];

  /**
   * How answers are read.
   *
   * @var array{allow_zero?: bool, round?: bool}
   */
  protected array $answers = [];

  /**
   * {@inheritdoc}
   */
  public function getKind(): ProviderKind {
    return ProviderKind::Price;
  }

  /**
   * {@inheritdoc}
   */
  public function getPlugin(): LivePriceProviderInterface {
    $plugin = parent::getPlugin();
    assert($plugin instanceof LivePriceProviderInterface);
    return $plugin;
  }

  /**
   * {@inheritdoc}
   */
  protected function getPluginManager(): PluginManagerInterface {
    $manager = \Drupal::service('plugin.manager.commerce_live_price_provider');
    assert($manager instanceof PluginManagerInterface);
    return $manager;
  }

  /**
   * {@inheritdoc}
   *
   * A displayed price may be a few minutes old; the price charged never is.
   */
  protected function defaultTtl(): array {
    return ['positive' => 300, 'negative' => 120];
  }

  /**
   * {@inheritdoc}
   *
   * A displayed price may be shown a minute past its lifetime while it is
   * refreshed, and for ten minutes when the provider is down, with a notice
   * that the cart confirms it. The cart never uses either.
   */
  protected function defaultStale(): array {
    return ['while_revalidate' => 60, 'if_error' => 600];
  }

  /**
   * {@inheritdoc}
   */
  public function getTransactionFailurePolicy(): string {
    $policy = $this->transaction['failure_policy'] ?? self::POLICY_FALLBACK;
    return in_array($policy, [self::POLICY_FALLBACK, self::POLICY_KEEP_LAST], TRUE) ? $policy : self::POLICY_FALLBACK;
  }

  /**
   * {@inheritdoc}
   */
  public function getKeepLastMaxAge(): int {
    return max(0, (int) ($this->transaction['keep_last_max_age'] ?? 3600));
  }

  /**
   * {@inheritdoc}
   */
  public function getTransactionReuseWindow(): int {
    return min(60, max(0, (int) ($this->transaction['reuse_window'] ?? 10)));
  }

  /**
   * {@inheritdoc}
   */
  public function setTransactionPolicy(string $failure_policy, int $keep_last_max_age, int $reuse_window): static {
    $this->transaction['failure_policy'] = $failure_policy;
    $this->transaction['keep_last_max_age'] = $keep_last_max_age;
    $this->transaction['reuse_window'] = $reuse_window;
    // Normalize through the getters.
    $this->transaction = [
      'failure_policy' => $this->getTransactionFailurePolicy(),
      'keep_last_max_age' => $this->getKeepLastMaxAge(),
      'reuse_window' => $this->getTransactionReuseWindow(),
      'placement_max_age' => $this->getPlacementMaxAge(),
      'block_checkout' => $this->blocksCheckoutWhenNotLive(),
    ];
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getPlacementMaxAge(): int {
    return min(86400, max(0, (int) ($this->transaction['placement_max_age'] ?? 300)));
  }

  /**
   * {@inheritdoc}
   */
  public function setPlacementMaxAge(int $seconds): static {
    $this->transaction['placement_max_age'] = min(86400, max(0, $seconds));
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function isPlacementCheckDue(int $fetched, int $now): bool {
    $max_age = $this->getPlacementMaxAge();
    // Timestamps are whole seconds, so "older than 0" would skip a price
    // fetched moments ago in the same second.
    return $max_age === 0 || $now - $fetched > $max_age;
  }

  /**
   * {@inheritdoc}
   */
  public function blocksCheckoutWhenNotLive(): bool {
    return (bool) ($this->transaction['block_checkout'] ?? FALSE);
  }

  /**
   * {@inheritdoc}
   */
  public function setBlocksCheckoutWhenNotLive(bool $block): static {
    $this->transaction['block_checkout'] = $block;
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function allowsZeroPrice(): bool {
    return (bool) ($this->answers['allow_zero'] ?? FALSE);
  }

  /**
   * {@inheritdoc}
   */
  public function setAllowZeroPrice(bool $allow): static {
    $this->answers['allow_zero'] = $allow;
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function roundsPrices(): bool {
    return (bool) ($this->answers['round'] ?? TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function setRoundPrices(bool $round): static {
    $this->answers['round'] = $round;
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function preSave(EntityStorageInterface $storage): void {
    $this->setTransactionPolicy($this->getTransactionFailurePolicy(), $this->getKeepLastMaxAge(), $this->getTransactionReuseWindow());
    $this->answers = ['allow_zero' => $this->allowsZeroPrice(), 'round' => $this->roundsPrices()];
    parent::preSave($storage);
  }

}
