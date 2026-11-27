<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache\Http;

/**
 * Resolves host names to IP addresses.
 */
interface HostResolverInterface {

  /**
   * Resolves a host name.
   *
   * @param string $host
   *   The host name (not an IP literal).
   *
   * @return string[]
   *   The IPv4 addresses, or the IPv6 addresses when there are none; empty
   *   when the name does not resolve.
   */
  public function resolve(string $host): array;

}
