<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Plugin\Commerce;

use Drupal\Component\Plugin\ConfigurableInterface;
use Drupal\Component\Plugin\DependentPluginInterface;
use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\Core\Plugin\PluginFormInterface;

/**
 * Behavior shared by live price and live availability provider plugins.
 *
 * A plugin only knows how to talk to one backend. Caching, the circuit
 * breaker, timeouts accounting, statistics and fallbacks are applied around
 * it by the module, so a plugin must not cache, retry or swallow failures:
 * it throws RemoteCallException (from the remote data component) and lets
 * the module decide what the storefront shows.
 *
 * @see \Drupal\remote_data_cache\Exception\RemoteCallException
 */
interface LiveProviderPluginInterface extends PluginInspectionInterface, ConfigurableInterface, DependentPluginInterface, PluginFormInterface {

  /**
   * Returns the plugin label.
   */
  public function label(): string;

  /**
   * Returns the most items one call may carry.
   *
   * Larger requests are split into several calls.
   */
  public function getBatchSize(): int;

  /**
   * Checks the configuration without calling the provider.
   *
   * @return string[]
   *   Log-safe descriptions of problems; empty when the configuration is
   *   usable. Shown on the status report.
   */
  public function checkConfiguration(): array;

  /**
   * Reacts to the removal of a configuration dependency.
   *
   * @param array<string, string[]> $dependencies
   *   The dependencies being removed, keyed by type.
   *
   * @return bool
   *   TRUE if the configuration changed and the owning entity must be saved.
   */
  public function onDependencyRemoval(array $dependencies): bool;

  /**
   * Tells the plugin which provider config entity it is running for.
   *
   * Used to label events and logs; plugins must not depend on it otherwise.
   */
  public function setProviderId(string $provider_id): void;

}
