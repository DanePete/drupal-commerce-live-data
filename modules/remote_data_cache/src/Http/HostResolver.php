<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache\Http;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Resolves host names to IP addresses for the SSRF guard.
 *
 * Results are cached for a minute: resolving costs a DNS round trip, and the
 * address checked is then pinned for the connection, so the cache never
 * weakens the guard.
 */
class HostResolver implements HostResolverInterface {

  /**
   * How long a resolution is reused, in seconds.
   */
  protected const int TTL = 60;

  /**
   * How long a failed resolution is remembered, in seconds.
   *
   * Name resolution blocks for the system resolver's own timeout, which PHP
   * cannot bound; remembering a failure keeps a DNS outage from stalling
   * every call.
   */
  protected const int FAILURE_TTL = 30;

  /**
   * Constructs a new HostResolver.
   */
  public function __construct(
    #[Autowire(service: 'cache.remote_data_cache')]
    protected CacheBackendInterface $cache,
    protected TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function resolve(string $host): array {
    $cid = 'resolve:' . $host;
    $cached = $this->cache->get($cid);
    if ($cached !== FALSE && is_array($cached->data)) {
      // An empty list is a cached failure: during a DNS outage each worker
      // stalls on the system resolver once per FAILURE_TTL, not per call.
      return $cached->data;
    }
    $addresses = array_values(array_unique(array_filter($this->lookup($host), [IpClassifier::class, 'isIp'])));
    $this->cache->set($cid, $addresses, $this->time->getCurrentTime() + ($addresses !== [] ? self::TTL : self::FAILURE_TTL));
    return $addresses;
  }

  /**
   * Asks the system resolver for a host's IPv4, then IPv6, addresses.
   *
   * @return string[]
   *   The addresses; empty when the name does not resolve.
   */
  protected function lookup(string $host): array {
    $addresses = gethostbynamel($host) ?: [];
    if ($addresses === []) {
      $records = @dns_get_record($host, DNS_AAAA);
      foreach (is_array($records) ? $records : [] as $record) {
        if (isset($record['ipv6']) && is_string($record['ipv6'])) {
          $addresses[] = $record['ipv6'];
        }
      }
    }
    return $addresses;
  }

}
