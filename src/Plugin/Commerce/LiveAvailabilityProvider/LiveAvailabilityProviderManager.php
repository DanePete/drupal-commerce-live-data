<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Plugin\Commerce\LiveAvailabilityProvider;

use Drupal\commerce_live_data\Attribute\LiveAvailabilityProvider;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;

/**
 * Manages live availability provider plugins.
 *
 * @see \Drupal\commerce_live_data\Attribute\LiveAvailabilityProvider
 * @see hook_commerce_live_availability_provider_info_alter()
 */
class LiveAvailabilityProviderManager extends DefaultPluginManager {

  /**
   * Constructs a new LiveAvailabilityProviderManager.
   *
   * @param \Traversable<string, string> $namespaces
   *   The namespaces to search for plugins.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_backend
   *   The discovery cache.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler.
   */
  public function __construct(\Traversable $namespaces, CacheBackendInterface $cache_backend, ModuleHandlerInterface $module_handler) {
    parent::__construct('Plugin/Commerce/LiveAvailabilityProvider', $namespaces, $module_handler, LiveAvailabilityProviderInterface::class, LiveAvailabilityProvider::class);
    $this->alterInfo('commerce_live_availability_provider_info');
    $this->setCacheBackend($cache_backend, 'commerce_live_availability_provider_plugins');
  }

}
