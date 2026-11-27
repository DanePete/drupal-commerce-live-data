<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Functional;

use Drupal\commerce_live_data\Entity\AvailabilityProvider;
use Drupal\commerce_live_data\Entity\Location;
use Drupal\commerce_live_data\Entity\PriceProvider;
use Drupal\key\Entity\Key;
use Drupal\remote_data_cache\CircuitState;
use Drupal\remote_data_cache\FailureReason;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the administrative forms and pages.
 */
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class AdminUiTest extends LiveDataBrowserTestBase {

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = ['help'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalLogin($this->drupalCreateUser([
      'administer commerce live data',
      'access administration pages',
      'administer site configuration',
      'access help pages',
    ]));
  }

  /**
   * Tests adding, editing and deleting a fake price provider.
   */
  public function testFakePriceProviderForm(): void {
    $this->drupalGet('/admin/commerce/config/live-data/price-providers');
    $this->assertSession()->pageTextContains('No providers yet.');
    $this->clickLink('Add price provider');

    // Switch the type without JavaScript, then configure it.
    $this->submitForm(['plugin' => 'fake'], 'Use this provider type');
    $this->assertSession()->fieldExists('configuration[prices]');
    $this->submitForm([
      'label' => 'Northwind ERP',
      'id' => 'northwind',
      'configuration[prices]' => "NW-1|bad amount",
    ], 'Save');
    $this->assertSession()->pageTextContains('Line 1 is not "SKU|amount|customer key|minimum quantity"');

    $this->submitForm([
      'configuration[prices]' => "NW-1|12.50\nNW-1|11.00|C-7|10",
      'configuration[currency_code]' => 'usd',
      'ttl[positive]' => '90',
      'ttl[negative]' => '15',
      'stale[while_revalidate]' => '30',
      'stale[if_error]' => '900',
      'circuit[threshold]' => '3',
      'circuit[cooldown]' => '45',
      'circuit[slow_ms]' => '1500',
      'circuit[budget_ms]' => '4000',
      'transaction[failure_policy]' => 'keep_last',
      'transaction[keep_last_max_age]' => '1800',
      'transaction[placement_max_age]' => '120',
      'transaction[block_checkout]' => TRUE,
      'answers[allow_zero]' => TRUE,
      'answers[round]' => FALSE,
    ], 'Save');
    $this->assertSession()->pageTextContains('Saved the Northwind ERP provider.');
    $this->assertSession()->pageTextContains('Fake (configured prices, for testing)');

    $provider = PriceProvider::load('northwind');
    $this->assertNotNull($provider);
    $this->assertSame('fake', $provider->getPluginId());
    $this->assertSame([
      ['sku' => 'NW-1', 'amount' => '12.50', 'customer' => '', 'min_quantity' => '1'],
      ['sku' => 'NW-1', 'amount' => '11.00', 'customer' => 'C-7', 'min_quantity' => '10'],
    ], $provider->getPluginConfiguration()['prices']);
    $this->assertSame('USD', $provider->getPluginConfiguration()['currency_code']);
    $this->assertSame(90, $provider->getPositiveTtl());
    $this->assertSame(15, $provider->getNegativeTtl());
    $this->assertSame(30, $provider->getStaleWhileRevalidate());
    $this->assertSame(900, $provider->getStaleIfError());
    $this->assertSame(3, $provider->getCircuitThreshold());
    $this->assertSame(45, $provider->getCircuitCooldown());
    $this->assertSame('keep_last', $provider->getTransactionFailurePolicy());
    $this->assertSame(1800, $provider->getKeepLastMaxAge());
    $this->assertSame(1500, $provider->getSlowCallThreshold());
    $this->assertSame(4000, $provider->getRequestBudget());
    $this->assertSame(120, $provider->getPlacementMaxAge());
    $this->assertTrue($provider->blocksCheckoutWhenNotLive());
    $this->assertTrue($provider->allowsZeroPrice());
    $this->assertFalse($provider->roundsPrices());

    // Editing keeps the configuration.
    $this->drupalGet($provider->toUrl('edit-form'));
    $this->assertSession()->fieldValueEquals('configuration[prices]', "NW-1|12.50||1\nNW-1|11.00|C-7|10");
    $this->submitForm(['status' => FALSE], 'Save');
    $this->assertFalse(PriceProvider::load('northwind')?->status());

    // Changing the radio without the switch button is refused, not saved.
    $this->drupalGet($provider->toUrl('edit-form'));
    $this->submitForm(['plugin' => 'http_json'], 'Save');
    $this->assertSession()->pageTextContains('Press "Use this provider type"');

    $this->drupalGet($provider->toUrl('delete-form'));
    $this->submitForm([], 'Delete');
    $this->assertNull(PriceProvider::load('northwind'));
  }

  /**
   * Tests the HTTP provider form: key, SSRF guard and timeouts.
   */
  public function testHttpProviderForm(): void {
    Key::create([
      'id' => 'erp_token',
      'label' => 'ERP token',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => 'token-abc'],
      'key_input' => 'text_field',
    ])->save();
    $this->drupalGet('/admin/commerce/config/live-data/price-providers/add');
    $this->submitForm(['plugin' => 'http_json'], 'Use this provider type');
    $edit = [
      'label' => 'ERP over HTTP',
      'id' => 'erp_http',
      'configuration[endpoint]' => 'https://127.0.0.1/prices',
      'configuration[auth_type]' => 'bearer',
      'configuration[auth_key]' => 'erp_token',
      'configuration[limits][connect_timeout]' => '3',
      'configuration[limits][timeout]' => '2',
    ];
    $this->submitForm($edit, 'Save');
    $this->assertSession()->pageTextContains('The endpoint resolves to a private, loopback, link-local or reserved address');
    $this->assertSession()->pageTextContains('The connect timeout cannot be longer than the total timeout.');

    $edit['configuration[limits][connect_timeout]'] = '0.5';
    $edit['configuration[network][allow_private_network]'] = TRUE;
    $this->submitForm($edit, 'Save');
    $this->assertSession()->pageTextContains('Saved the ERP over HTTP provider.');
    $provider = PriceProvider::load('erp_http');
    $this->assertNotNull($provider);
    $configuration = $provider->getPluginConfiguration();
    $this->assertSame(0.5, $configuration['connect_timeout']);
    $this->assertSame(2.0, $configuration['timeout']);
    $this->assertTrue($configuration['allow_private_network']);
    $this->assertContains('key.key.erp_token', $provider->getDependencies()['config']);
    // The secret is never in the exported configuration.
    $this->assertStringNotContainsString('token-abc', serialize($this->config('commerce_live_data.price_provider.erp_http')->get()));
  }

  /**
   * Tests the availability provider and location forms.
   */
  public function testAvailabilityAndLocations(): void {
    $this->drupalGet('/admin/commerce/config/live-data/availability-providers/add');
    $this->submitForm(['plugin' => 'fake'], 'Use this provider type');
    $this->submitForm([
      'label' => 'Stock',
      'id' => 'stock',
      'configuration[availability]' => "NW-1|N1|12\nNW-1|S1|0",
      'configuration[backorderable]' => "NW-1",
      'enforce' => TRUE,
    ], 'Save');
    $provider = AvailabilityProvider::load('stock');
    $this->assertNotNull($provider);
    $this->assertTrue($provider->enforcesAvailability());
    $this->assertFalse($provider->variesByCustomer(), 'Availability is shared by default.');
    $this->assertSame(0, $provider->getStaleWhileRevalidate(), 'Availability is never served stale by default.');
    $this->assertSame(0, $provider->getStaleIfError());
    $this->assertSame(['NW-1'], $provider->getPluginConfiguration()['backorderable']);

    $this->drupalGet('/admin/commerce/config/live-data/locations');
    $this->assertSession()->pageTextContains('No locations yet.');
    $this->clickLink('Add location');
    $this->submitForm(['label' => 'North DC', 'id' => 'north', 'code' => 'N1', 'weight' => '0'], 'Save');
    $this->assertSession()->pageTextContains('Saved the North DC location.');
    $this->clickLink('Add location');
    $this->submitForm(['label' => 'Duplicate', 'id' => 'duplicate', 'code' => 'N1'], 'Save');
    $this->assertSession()->pageTextContains('Another location already uses the code N1.');
    $this->assertNotNull(Location::load('north'));
    $this->assertNull(Location::load('duplicate'));

    // A provider reporting codes no location carries: shown to staff.
    $this->container->get('commerce_live_data.location_repository')->recordMismatch('stock', ['north', 'south']);
    $this->drupalGet('/admin/commerce/config/live-data');
    $this->assertSession()->pageTextContains('Location codes');
    $this->assertSession()->pageTextContains('match none of your locations (N1)');
    $this->assertSession()->pageTextContains('north, south');
    $this->drupalGet('/admin/reports/status');
    $this->assertSession()->pageTextContains('Provider codes match no location');
  }

  /**
   * Tests the settings form.
   */
  public function testSettingsForm(): void {
    $this->drupalGet('/admin/commerce/config/live-data/settings');
    $this->submitForm(['source' => 'field'], 'Save configuration');
    $this->assertSession()->pageTextContains('Select the user field that holds the customer key.');

    $this->submitForm([
      'source' => 'uid',
      'anonymous_customer_key' => 'WEB',
      'price_display' => 'login',
      'batch_size' => '25',
      'client_timeout' => '8',
      'retention_days' => '14',
      'fallback_interval' => '120',
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $settings = $this->config('commerce_live_data.settings');
    $this->assertSame('WEB', $settings->get('anonymous.customer_key'));
    $this->assertSame('login', $settings->get('anonymous.price_display'));
    $this->assertSame(25, $settings->get('fragments.batch_size'));
    $this->assertSame(8, $settings->get('fragments.client_timeout'));
    $this->assertSame(14, $this->config('remote_data_cache.settings')->get('statistics.retention_days'));
    $this->assertSame(120, $settings->get('logging.fallback_interval'));

    $this->submitForm(['batch_size' => '500'], 'Save configuration');
    $this->assertSession()->pageTextContains('must be lower than or equal to 100');
  }

  /**
   * Tests the status page, circuit reset and test lookup.
   */
  public function testStatusResetAndTest(): void {
    $this->drupalGet('/admin/commerce/config/live-data');
    $this->assertSession()->pageTextContains('None yet.');
    $provider = $this->createFakePriceProvider([['NW-9', '7.25']], ['circuit' => ['threshold' => 1, 'cooldown' => 600]]);
    $breaker = $this->container->get('remote_data_cache.circuit_breaker');
    $breaker->recordFailure($provider);
    $this->container->get('remote_data_cache.health')->recordFailure($provider, FailureReason::Timeout, 'No complete response within 2.5 seconds.', 2500);

    $this->drupalGet('/admin/commerce/config/live-data');
    $this->assertSession()->pageTextContains('ERP prices');
    $this->assertSession()->pageTextContains('Open (calls skipped)');
    $this->assertSession()->pageTextContains('Next probe in');
    $this->assertSession()->pageTextContains('Recent failures of ERP prices');
    $this->assertSession()->pageTextContains('No complete response within 2.5 seconds.');
    $this->assertSession()->elementExists('css', 'table caption');

    // The status report warns while a circuit is open.
    $this->drupalGet('/admin/reports/status');
    $this->assertSession()->pageTextContains('Commerce Live Data circuit breakers');
    $this->assertSession()->pageTextContains('Providers are being skipped');

    $this->drupalGet($provider->toUrl('reset-circuit-form'));
    $this->assertSession()->pageTextContains('after 1 failure in a row');
    $this->submitForm([], 'Reset circuit breaker');
    $this->assertSession()->pageTextContains('The circuit breaker of ERP prices is closed.');
    $this->assertSame(CircuitState::Closed, $breaker->getRecord($provider)['state']);

    $this->drupalGet($provider->toUrl('test-form'));
    $this->submitForm(['sku' => 'NW-9', 'quantity' => '2'], 'Run lookup');
    $this->assertSession()->pageTextContains('Price found');
    $this->assertSession()->pageTextContains('7.25 USD');
    $this->submitForm(['sku' => 'NOPE', 'quantity' => '1'], 'Run lookup');
    $this->assertSession()->pageTextContains('No price for this item');
    $this->submitForm(['sku' => 'NW-9', 'quantity' => '0'], 'Run lookup');
    $this->assertSession()->pageTextContains('Quantity must be higher than or equal to');
  }

  /**
   * Tests the help page.
   */
  public function testHelp(): void {
    $this->drupalGet('/admin/help/commerce_live_data');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('never a cached display price');
    $this->assertSession()->linkExists('status page');
  }

  /**
   * Tests that a real install leaves no entity definition update pending.
   */
  public function testNoPendingEntityUpdates(): void {
    $this->assertFalse($this->container->get('entity.definition_update_manager')->needsUpdates());
    $this->drupalGet('/admin/reports/status');
    $this->assertSession()->pageTextNotContains('Mismatched entity and/or field definitions');
  }

}
