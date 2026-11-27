<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\remote_data_cache\Statistics;

/**
 * Hook implementations for Remote Data Cache.
 */
final class RemoteDataCacheHooks {

  /**
   * Constructs a new RemoteDataCacheHooks.
   */
  public function __construct(
    protected Statistics $statistics,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
  ) {}

  /**
   * Implements hook_cron().
   *
   * Removes statistics older than the configured retention.
   */
  #[Hook('cron')]
  public function cron(): void {
    $days = min(90, max(1, (int) ($this->configFactory->get('remote_data_cache.settings')->get('statistics.retention_days') ?? 7)));
    $this->statistics->purge($this->time->getCurrentTime() - $days * 86400);
  }

}
