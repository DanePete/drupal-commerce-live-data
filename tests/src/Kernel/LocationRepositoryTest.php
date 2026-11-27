<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce_live_data\Entity\Location;
use Drupal\commerce_live_data\Hook\CommerceLiveDataRequirements;
use Drupal\commerce_live_data\LocationRepository;
use Drupal\commerce_live_data\Provider\AvailabilityResponse;
use Drupal\commerce_stock_local\Entity\StockLocation;
use Drupal\commerce_stock_local\Entity\StockLocationType;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the location sources: this module's entities and Commerce Stock.
 */
#[CoversClass(LocationRepository::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class LocationRepositoryTest extends LiveDataKernelTestBase {

  /**
   * Tests this module's locations: enabled only, weight order, by code.
   */
  public function testConfigLocations(): void {
    Location::create(['id' => 'b', 'label' => 'Bravo', 'code' => 'B', 'weight' => 5])->save();
    Location::create(['id' => 'a', 'label' => 'Alpha', 'code' => 'A', 'weight' => 5])->save();
    Location::create(['id' => 'c', 'label' => 'Charlie', 'code' => 'C', 'weight' => -1])->save();
    Location::create(['id' => 'd', 'label' => 'Delta', 'code' => 'D', 'status' => FALSE])->save();
    $repository = $this->container->get('commerce_live_data.location_repository');
    $this->assertSame(LocationRepository::SOURCE_CONFIG, $repository->getSource());
    $this->assertSame(['C', 'A', 'B'], array_keys($repository->getLocations()));
    $this->assertSame('Alpha', $repository->getLocations()['A']->label);
    $this->assertContains('config:commerce_live_data_location_list', $repository->getCacheTags());
  }

  /**
   * Tests reusing Commerce Stock locations, with a code field.
   */
  public function testCommerceStockLocations(): void {
    // Commerce Stock has no Drupal 12 release; where it is not installed
    // (the Drupal 12 testbed), there is nothing to read locations from.
    if (!$this->container->get('extension.list.module')->exists('commerce_stock_local')) {
      $this->markTestSkipped('Commerce Stock is not installed (it has no Drupal 12 release).');
    }
    $this->enableModules(['commerce_stock', 'commerce_stock_local']);
    $this->installEntitySchema('commerce_stock_location');
    $this->installConfig(['commerce_stock_local']);
    if (!StockLocationType::load('default')) {
      StockLocationType::create(['id' => 'default', 'label' => 'Default'])->save();
    }
    $north = StockLocation::create(['type' => 'default', 'name' => 'North warehouse', 'status' => TRUE]);
    $north->save();
    StockLocation::create(['type' => 'default', 'name' => 'Closed site', 'status' => FALSE])->save();
    Location::create(['id' => 'ignored', 'label' => 'Ignored', 'code' => 'X'])->save();

    $repository = $this->container->get('commerce_live_data.location_repository');
    $repository->reset();
    $this->assertSame(LocationRepository::SOURCE_COMMERCE_STOCK, $repository->getSource());
    $locations = $repository->getLocations();
    // The stock location ID is the code; inactive locations are left out.
    $this->assertSame([(string) $north->id()], array_map('strval', array_keys($locations)));
    $this->assertSame('North warehouse', $locations[(string) $north->id()]->label);
    $this->assertContains('commerce_stock_location_list', $repository->getCacheTags());
    $this->assertTrue($repository->usesStockIdsAsCodes(), 'The status report can warn that no ERP knows these codes.');
    $this->createAvailabilityProvider([]);
    $this->container->get('commerce_live_data.provider_repository')->reset();
    $requirements = $this->requirements()->runtime();
    $this->assertSame(RequirementSeverity::Warning, $requirements['commerce_live_data_location_codes']['severity']);

    // Forcing the module's own locations.
    $this->config('commerce_live_data.settings')->set('locations.source', 'config')->save();
    $repository->reset();
    $this->assertSame(['X'], array_keys($repository->getLocations()));
    $this->assertFalse($repository->usesStockIdsAsCodes());
  }

  /**
   * Tests that codes matching no location make availability unknown.
   *
   * A mapping mistake must never read as "out of stock", and must be
   * visible to staff.
   */
  public function testUnmatchedCodes(): void {
    Location::create(['id' => 'north', 'label' => 'North', 'code' => 'N1'])->save();
    $repository = $this->container->get('commerce_live_data.location_repository');
    $locations = $repository->getLocations();
    $known = new AvailabilityResponse(TRUE, ['N1' => '3', 'Z9' => '8']);
    $this->assertSame(['N1' => '3'], $repository->allowedQuantities($known, $locations, 'erp_stock'));
    $this->assertSame([], $repository->getMismatches(), 'Some codes matched: nothing to report.');

    $unknown = new AvailabilityResponse(TRUE, ['north' => '25']);
    $this->assertNull($repository->allowedQuantities($unknown, $locations, 'erp_stock'));
    $mismatches = $repository->getMismatches();
    $this->assertArrayHasKey('erp_stock', $mismatches);
    $this->assertSame(['north'], $mismatches['erp_stock']['codes']);
    $this->createAvailabilityProvider([]);
    $this->container->get('commerce_live_data.provider_repository')->reset();
    $requirements = $this->requirements()->runtime();
    $this->assertSame(RequirementSeverity::Warning, $requirements['commerce_live_data_location_mismatch']['severity']);

    // An answer that lists no locations at all is "none left", not unknown.
    $this->assertSame([], $repository->allowedQuantities(new AvailabilityResponse(TRUE, []), $locations, 'erp_stock'));
  }

  /**
   * Returns the requirements hook service.
   */
  protected function requirements(): CommerceLiveDataRequirements {
    $requirements = $this->container->get(CommerceLiveDataRequirements::class);
    $this->assertInstanceOf(CommerceLiveDataRequirements::class, $requirements);
    return $requirements;
  }

}
