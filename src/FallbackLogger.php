<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data;

use Drupal\commerce_live_data\Entity\ProviderInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\remote_data_cache\FailureReason;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Logs display fallbacks clearly, without flooding the log during an outage.
 *
 * Every fallback is counted on the status page. The log gets one line per
 * provider per interval, shared by all PHP workers through the cache, so an
 * outage that touches every page view still reads as one clear entry a
 * minute. Transaction fallbacks are logged individually elsewhere.
 */
final class FallbackLogger {

  /**
   * Constructs a new FallbackLogger.
   */
  public function __construct(
    #[Autowire(service: 'cache.default')]
    protected CacheBackendInterface $cache,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
    #[Autowire(service: 'logger.channel.commerce_live_data')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * Logs that a display lookup fell back, at most once per interval.
   */
  public function logDisplayFallback(ProviderInterface $provider, FailureReason $reason): void {
    $interval = (int) ($this->configFactory->get('commerce_live_data.settings')->get('logging.fallback_interval') ?? 60);
    $cid = 'commerce_live_data:fallback_logged:' . $provider->getSourceKey();
    if ($interval > 0 && $this->cache->get($cid) !== FALSE) {
      return;
    }
    $context = [
      '%provider' => $provider->id(),
      '@reason' => $reason->logLabel(),
      '@interval' => $interval,
      '@stale' => $provider->getStaleIfError(),
    ];
    $price = $provider->getKind() === ProviderKind::Price;
    if ($provider->getStaleIfError() > 0) {
      $message = $price
        ? 'Live price provider %provider is unavailable (@reason); customers see their last known price, up to @stale seconds past its lifetime, or else the catalog price, with a notice. Further fallbacks are counted on the status page and logged at most every @interval seconds.'
        : 'Live availability provider %provider is unavailable (@reason); customers see the last known availability, up to @stale seconds past its lifetime, or else none. Further fallbacks are counted on the status page and logged at most every @interval seconds.';
    }
    else {
      $message = $price
        ? 'Live price provider %provider is unavailable (@reason); customers see catalog prices with a notice. Further fallbacks are counted on the status page and logged at most every @interval seconds.'
        : 'Live availability provider %provider is unavailable (@reason); availability is hidden. Further fallbacks are counted on the status page and logged at most every @interval seconds.';
    }
    $this->logger->warning($message, $context);
    if ($interval > 0) {
      $this->cache->set($cid, TRUE, $this->time->getCurrentTime() + $interval);
    }
  }

}
