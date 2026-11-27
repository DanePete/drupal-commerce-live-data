<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data;

use Drupal\remote_data_cache\Http\HostResolverInterface;

/**
 * Resolves made-up host names from a fixed table, without DNS.
 */
final class StaticHostResolver implements HostResolverInterface {

  /**
   * Addresses keyed by host name.
   *
   * @var array<string, string[]>
   */
  public static array $hosts = [];

  /**
   * {@inheritdoc}
   */
  public function resolve(string $host): array {
    return self::$hosts[$host] ?? [];
  }

}
