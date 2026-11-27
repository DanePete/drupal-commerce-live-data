<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Smoke test: the module installs and its services build.
 */
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class InstallTest extends LiveDataKernelTestBase {

  /**
   * Tests that every public service can be built.
   */
  public function testServicesBuild(): void {
    foreach ([
      'commerce_live_data.price_manager',
      'commerce_live_data.availability_manager',
      'commerce_live_data.fragment_builder',
      'commerce_live_data.lazy_builder',
      'commerce_live_data.price_resolver',
      'cache_context.commerce_live_data_customer',
      'remote_data_cache.cache',
      'remote_data_cache.circuit_breaker',
      'remote_data_cache.health',
      'remote_data_cache.statistics',
      'remote_data_cache.invoker',
      'remote_data_cache.fetcher',
      'remote_data_cache.host_resolver',
      'remote_data_cache.url_guard',
      'remote_data_cache.http_client',
      'cache.remote_data_cache',
      'logger.channel.remote_data_cache',
    ] as $id) {
      $this->assertIsObject($this->container->get($id), $id);
    }
  }

}
