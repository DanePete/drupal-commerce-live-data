<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Functional;

use Drupal\commerce_live_data\Drush\Commands\CommerceLiveDataCommands;
use Drupal\remote_data_cache\CircuitState;
use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Drush commands against a real test site.
 */
#[CoversClass(CommerceLiveDataCommands::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class DrushCommandsTest extends LiveDataBrowserTestBase {

  use DrushTestTrait;

  /**
   * Returns everything the last command printed, on either stream.
   */
  protected function allOutput(): string {
    return $this->getOutput() . "\n" . $this->getErrorOutput();
  }

  /**
   * Tests status, check, lookup, reset and invalidate.
   */
  public function testCommands(): void {
    $provider = $this->createFakePriceProvider(
      [['DR-1', '4.20'], ['DR-1', '3.90', 'C-55']],
      ['circuit' => ['threshold' => 1, 'cooldown' => 600]],
    );

    $this->drush('commerce-live-data:status', [], ['format' => 'json']);
    $rows = json_decode($this->getOutput(), TRUE);
    $this->assertIsArray($rows);
    $this->assertSame('erp_prices', $rows[0]['id']);
    $this->assertSame('closed', $rows[0]['circuit']);

    $this->drush('commerce-live-data:check');
    $this->assertStringContainsString('all circuits closed', $this->allOutput());

    $this->drush('commerce-live-data:lookup', ['price', 'erp_prices', 'DR-1'], ['customer' => 'C-55', 'quantity' => '3']);
    $this->assertStringContainsString('Price: 3.90 USD', $this->getOutput());

    $this->drush('commerce-live-data:lookup', ['price', 'nope', 'DR-1'], [], NULL, NULL, 1);

    // An open circuit makes check fail, for monitoring and deploy scripts.
    $this->container->get('remote_data_cache.circuit_breaker')->recordFailure($provider);
    $this->drush('commerce-live-data:check', [], [], NULL, NULL, 1);
    $this->assertStringContainsString('circuit open', $this->allOutput());

    $this->drush('commerce-live-data:reset-circuit', ['price', 'erp_prices']);
    $this->assertSame(CircuitState::Closed, $this->container->get('remote_data_cache.circuit_breaker')->getRecord($provider)['state']);

    $this->drush('commerce-live-data:invalidate', [], ['sku' => 'DR-1,DR-2']);
    $this->assertStringContainsString('Invalidated live data for 2 SKU(s).', $this->allOutput());
    $this->drush('commerce-live-data:invalidate', [], [], NULL, NULL, 1);
  }

}
