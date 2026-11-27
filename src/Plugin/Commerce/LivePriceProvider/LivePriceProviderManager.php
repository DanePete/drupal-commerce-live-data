<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Plugin\Commerce\LivePriceProvider;

use Drupal\commerce_live_data\Attribute\LivePriceProvider;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;

/**
 * Manages live price provider plugins.
 *
 * @see \Drupal\commerce_live_data\Attribute\LivePriceProvider
 * @see hook_commerce_live_price_provider_info_alter()
 */
class LivePriceProviderManager extends DefaultPluginManager {

  /**
   * Constructs a new LivePriceProviderManager.
   *
   * @param \Traversable<string, string> $namespaces
   *   The namespaces to search for plugins.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_backend
   *   The discovery cache.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler.
   */
  public function __construct(\Traversable $namespaces, CacheBackendInterface $cache_backend, ModuleHandlerInterface $module_handler) {
    parent::__construct('Plugin/Commerce/LivePriceProvider', $namespaces, $module_handler, LivePriceProviderInterface::class, LivePriceProvider::class);
    $this->alterInfo('commerce_live_price_provider_info');
    $this->setCacheBackend($cache_backend, 'commerce_live_price_provider_plugins');
  }

}
