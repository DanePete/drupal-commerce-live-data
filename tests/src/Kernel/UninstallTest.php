<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce_live_data\Entity\Location;
use Drupal\commerce_live_data\LookupPurpose;
use Drupal\remote_data_cache\Statistics;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that uninstalling removes everything the module created.
 */
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class UninstallTest extends LiveDataKernelTestBase {

  /**
   * Tests that config, state, the table and the cache bin are removed.
   */
  public function testUninstall(): void {
    $this->installSchema('user', ['users_data']);
    $customer = $this->createCustomer('ida');
    $variation = $this->createVariation('UN-1', '10.00');
    $provider = $this->createPriceProvider([['UN-1', '9.00']]);
    $this->createAvailabilityProvider([['UN-1', 'N1', '1']]);
    Location::create(['id' => 'north', 'label' => 'North', 'code' => 'N1'])->save();
    $this->container->get('commerce_live_data.price_manager')->lookup($variation, '1', $customer, $this->store, LookupPurpose::Display);
    $cid = $this->container->get('commerce_live_data.price_manager')->getLookupId($variation, '1', $customer, $this->store);
    $this->assertNotNull($cid);
    $this->assertNotFalse(\Drupal::cache('remote_data_cache')->get($cid), 'The answer is in the shared bin.');
    $this->container->get('remote_data_cache.circuit_breaker')->recordFailure($provider);
    $this->container->get('remote_data_cache.statistics')->flush();
    $schema = \Drupal::database()->schema();
    $this->assertTrue($schema->tableExists(Statistics::TABLE));
    $this->assertNotEmpty(\Drupal::keyValue('remote_data_cache.circuit')->getAll());
    $this->assertNotEmpty(\Drupal::keyValue('remote_data_cache.health')->getAll());
    $this->assertTrue($this->container->get('entity_field.manager')->getBaseFieldDefinitions('commerce_product_variation')['live_availability']->isComputed());

    // Another consumer of Remote Data Cache keeps its records.
    \Drupal::keyValue('remote_data_cache.circuit')->set('crm:accounts', ['state' => 'closed']);
    \Drupal::database()->insert(Statistics::TABLE)->fields(['source' => 'crm:accounts', 'bucket' => 0, 'lookups' => 3])->execute();

    $this->container->get('module_installer')->uninstall(['commerce_live_data_test', 'commerce_live_data']);

    $this->assertTrue($schema->tableExists(Statistics::TABLE), 'The table belongs to Remote Data Cache.');
    $sources = \Drupal::database()->select(Statistics::TABLE, 's')->fields('s', ['source'])->execute()?->fetchCol() ?: [];
    $this->assertSame(['crm:accounts'], $sources, "Only this module's counters are removed.");
    $this->assertSame(['crm:accounts'], array_keys(\Drupal::keyValue('remote_data_cache.circuit')->getAll()));
    // Core flushes every cache bin on uninstall, the shared one included.
    $this->assertFalse(\Drupal::cache('remote_data_cache')->get($cid), 'No answer is left in the shared bin.');
    $this->assertSame([], \Drupal::keyValue('remote_data_cache.health')->getAll());
    $this->assertSame([], \Drupal::configFactory()->listAll('commerce_live_data.'));
    $this->assertArrayNotHasKey('live_availability', \Drupal::service('entity_field.manager')->getBaseFieldDefinitions('commerce_product_variation'));
    $this->assertArrayNotHasKey('commerce_product_variation', \Drupal::entityDefinitionUpdateManager()->getChangeSummary(), 'No variation definition update is pending.');

    // Uninstalling the component removes everything it kept.
    $this->container->get('module_installer')->uninstall(['remote_data_cache']);
    $this->assertFalse($schema->tableExists(Statistics::TABLE));
    $this->assertSame([], \Drupal::keyValue('remote_data_cache.circuit')->getAll());
    $this->assertSame([], \Drupal::configFactory()->listAll('remote_data_cache.'));
  }

  /**
   * Tests that the computed field leaves no variation update pending.
   */
  public function testNoPendingEntityUpdates(): void {
    // The computed field needs no storage, so the variation entity type has
    // no pending update. (A full check, which needs a real install, is in
    // the functional InstallUninstallTest.)
    $this->assertArrayNotHasKey('commerce_product_variation', \Drupal::entityDefinitionUpdateManager()->getChangeSummary());
  }

}
