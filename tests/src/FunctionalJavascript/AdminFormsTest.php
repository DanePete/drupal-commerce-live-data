<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\FunctionalJavascript;

use Behat\Mink\Element\NodeElement;
use Drupal\commerce_live_data\Entity\AvailabilityProvider;
use Drupal\commerce_live_data\Entity\Location;
use Drupal\commerce_live_data\Entity\PriceProvider;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\key\Entity\Key;
use Drupal\remote_data_cache\CircuitState;
use Drupal\Tests\commerce\FunctionalJavascript\CommerceWebDriverTestBase;
use Drupal\Tests\commerce_live_data\Traits\LiveDataSetupTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Drives every administrative form in a real browser, at a person's pace.
 *
 * A person types into a field and presses Save straight away. So each form
 * here ends with the last edit followed at once by the button, with no wait
 * on anything in between; the waits are before the last edit (a person reads
 * the screen) and after the press (the result). Nothing in this module's
 * forms uses #ajax, so a late wait would be hiding a race, not covering one.
 */
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class AdminFormsTest extends CommerceWebDriverTestBase {

  use LiveDataSetupTrait;

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = [
    'commerce_product',
    'commerce_order',
    'commerce_cart',
    'key',
    'commerce_live_data',
    'commerce_live_data_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->placeBlock('system_messages_block');
    $this->continueAsAnonymous();
    $this->drupalLogin($this->drupalCreateUser([
      'administer commerce live data',
      'access administration pages',
      'administer site configuration',
    ]));
  }

  /**
   * Tests adding, editing and deleting a price provider by hand.
   */
  public function testPriceProviderForm(): void {
    $page = $this->getSession()->getPage();
    $assert = $this->assertSession();
    $this->drupalGet('/admin/commerce/config/live-data/price-providers/add');
    $page->selectFieldOption('plugin', 'fake');
    $page->pressButton('Use this provider type');
    $this->assertNotNull($assert->waitForField('configuration[prices]'));

    $this->typeName('Acme ERP', 'acme_erp');
    $page->fillField('configuration[prices]', 'ACME-1|bad amount');
    $page->pressButton('Save');
    $this->assertTrue($assert->waitForText('Line 1 is not "SKU|amount|customer key|minimum quantity"'));

    // The keep-last field is hidden until the policy asks for it.
    $this->assertFalse($this->visible('transaction[keep_last_max_age]'));
    $page->selectFieldOption('transaction[failure_policy]', 'keep_last');
    $this->assertNotNull($assert->waitForElementVisible('css', '[name="transaction[keep_last_max_age]"]'));
    $this->openAllDetails();
    $page->fillField('configuration[prices]', "ACME-1|12.50\nACME-1|11.00|C-7|10");
    $page->fillField('configuration[currency_code]', 'usd');
    $page->fillField('ttl[positive]', '90');
    $page->fillField('ttl[negative]', '15');
    $page->fillField('stale[while_revalidate]', '30');
    $page->fillField('stale[if_error]', '900');
    $page->fillField('circuit[threshold]', '3');
    $page->fillField('circuit[cooldown]', '45');
    $page->fillField('circuit[slow_ms]', '1500');
    $page->fillField('circuit[budget_ms]', '4000');
    $page->fillField('transaction[keep_last_max_age]', '1800');
    $page->checkField('transaction[block_checkout]');
    $page->checkField('answers[allow_zero]');
    $page->uncheckField('answers[round]');
    // The last edit, then Save at once.
    $page->fillField('transaction[placement_max_age]', '120');
    $page->pressButton('Save');
    $this->assertTrue($assert->waitForText('Saved the Acme ERP provider.'));

    $provider = PriceProvider::load('acme_erp');
    $this->assertNotNull($provider);
    $this->assertSame([
      ['sku' => 'ACME-1', 'amount' => '12.50', 'customer' => '', 'min_quantity' => '1'],
      ['sku' => 'ACME-1', 'amount' => '11.00', 'customer' => 'C-7', 'min_quantity' => '10'],
    ], $provider->getPluginConfiguration()['prices']);
    $this->assertSame('USD', $provider->getPluginConfiguration()['currency_code']);
    $this->assertSame(90, $provider->getPositiveTtl());
    $this->assertSame(15, $provider->getNegativeTtl());
    $this->assertSame(30, $provider->getStaleWhileRevalidate());
    $this->assertSame(900, $provider->getStaleIfError());
    $this->assertSame(3, $provider->getCircuitThreshold());
    $this->assertSame(45, $provider->getCircuitCooldown());
    $this->assertSame(1500, $provider->getSlowCallThreshold());
    $this->assertSame(4000, $provider->getRequestBudget());
    $this->assertSame('keep_last', $provider->getTransactionFailurePolicy());
    $this->assertSame(1800, $provider->getKeepLastMaxAge());
    $this->assertSame(120, $provider->getPlacementMaxAge());
    $this->assertTrue($provider->blocksCheckoutWhenNotLive());
    $this->assertTrue($provider->allowsZeroPrice());
    $this->assertFalse($provider->roundsPrices());

    // Edit: change one number and press Save at once.
    $this->drupalGet($provider->toUrl('edit-form'));
    $this->assertSame("ACME-1|12.50||1\nACME-1|11.00|C-7|10", $page->findField('configuration[prices]')?->getValue());
    $page->fillField('ttl[positive]', '75');
    $page->pressButton('Save');
    $this->assertTrue($assert->waitForText('Saved the Acme ERP provider.'));
    $this->assertSame(75, PriceProvider::load('acme_erp')?->getPositiveTtl());

    // Disable: clear Enabled, Save at once.
    $this->drupalGet($provider->toUrl('edit-form'));
    $page->uncheckField('status');
    $page->pressButton('Save');
    $this->assertTrue($assert->waitForText('Saved the Acme ERP provider.'));
    $this->assertFalse(PriceProvider::load('acme_erp')->status());

    // The type radios only take effect through their button.
    $this->drupalGet($provider->toUrl('edit-form'));
    $page->selectFieldOption('plugin', 'http_json');
    $page->pressButton('Save');
    $this->assertTrue($assert->waitForText('Press "Use this provider type"'));

    $this->drupalGet($provider->toUrl('delete-form'));
    $page->pressButton('Delete');
    $this->assertTrue($assert->waitForText('has been deleted'));
    $this->assertNull(PriceProvider::load('acme_erp'));
  }

  /**
   * Tests the HTTP provider form: key, authentication, guard and timeouts.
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
    $page = $this->getSession()->getPage();
    $assert = $this->assertSession();
    $this->drupalGet('/admin/commerce/config/live-data/price-providers/add');
    $page->selectFieldOption('plugin', 'http_json');
    $page->pressButton('Use this provider type');
    $this->assertNotNull($assert->waitForField('configuration[endpoint]'));

    $this->typeName('Acme over HTTP', 'acme_over_http');
    $page->fillField('configuration[endpoint]', 'https://127.0.0.1/prices');
    // The key and header fields appear with the authentication type.
    // With no authentication the key field is hidden; a bearer token shows it.
    $page->selectFieldOption('configuration[auth_type]', 'none');
    $this->assertJsCondition('jQuery(\'[name="configuration[auth_key]"]\').is(\':hidden\')');
    $page->selectFieldOption('configuration[auth_type]', 'bearer');
    $this->assertNotNull($assert->waitForElementVisible('css', '[name="configuration[auth_key]"]'));
    $this->assertFalse($this->visible('configuration[auth_header]'));
    $page->selectFieldOption('configuration[auth_key]', 'erp_token');
    $page->selectFieldOption('configuration[auth_type]', 'header');
    $this->assertNotNull($assert->waitForElementVisible('css', '[name="configuration[auth_header]"]'));
    $page->fillField('configuration[auth_header]', 'X-Api-Key');
    $page->fillField('configuration[limits][connect_timeout]', '3');
    // The last edit, then Save at once.
    $page->fillField('configuration[limits][timeout]', '2');
    $page->pressButton('Save');
    $this->assertTrue($assert->waitForText('The endpoint resolves to a private, loopback, link-local or reserved address'));
    $this->assertTrue($assert->waitForText('The connect timeout cannot be longer than the total timeout.'));

    // Fix both and Save: the last edit is the private network checkbox.
    $page->fillField('configuration[limits][connect_timeout]', '0.5');
    $this->openAllDetails();
    $page->checkField('configuration[network][allow_private_network]');
    $page->pressButton('Save');
    $this->assertTrue($assert->waitForText('Saved the Acme over HTTP provider.'));

    $provider = PriceProvider::load('acme_over_http');
    $this->assertNotNull($provider);
    $configuration = $provider->getPluginConfiguration();
    $this->assertSame(0.5, $configuration['connect_timeout']);
    $this->assertSame(2.0, $configuration['timeout']);
    $this->assertSame('header', $configuration['auth_type']);
    $this->assertSame('erp_token', $configuration['auth_key']);
    $this->assertSame('X-Api-Key', $configuration['auth_header']);
    $this->assertTrue($configuration['allow_private_network']);
    $this->assertStringNotContainsString('token-abc', serialize($this->config('commerce_live_data.price_provider.acme_over_http')->get()));
  }

  /**
   * Tests the availability provider and location forms.
   */
  public function testAvailabilityProviderAndLocationForms(): void {
    $page = $this->getSession()->getPage();
    $assert = $this->assertSession();
    $this->drupalGet('/admin/commerce/config/live-data/availability-providers/add');
    $page->selectFieldOption('plugin', 'fake');
    $page->pressButton('Use this provider type');
    $this->assertNotNull($assert->waitForField('configuration[availability]'));
    $this->typeName('Acme stock', 'acme_stock');
    $page->fillField('configuration[backorderable]', 'ACME-1');
    $page->checkField('enforce');
    // The last edit is the stock list.
    $page->fillField('configuration[availability]', "ACME-1|N1|12\nACME-1|S1|0");
    $page->pressButton('Save');
    $this->assertTrue($assert->waitForText('Saved the Acme stock provider.'));
    $provider = AvailabilityProvider::load('acme_stock');
    $this->assertNotNull($provider);
    $this->assertTrue($provider->enforcesAvailability());
    $this->assertSame(['ACME-1'], $provider->getPluginConfiguration()['backorderable']);
    $this->assertCount(2, $provider->getPluginConfiguration()['availability']);

    // Locations.
    $this->drupalGet('/admin/commerce/config/live-data/locations');
    $page->clickLink('Add location');
    $this->assertNotNull($assert->waitForField('code'));
    $this->typeName('North DC', 'north_dc');
    $page->fillField('weight', '2');
    $page->fillField('code', 'N1');
    $page->pressButton('Save');
    $this->assertTrue($assert->waitForText('Saved the North DC location.'));
    $this->assertSame('N1', Location::load('north_dc')?->getCode());

    $page->clickLink('Add location');
    $this->assertNotNull($assert->waitForField('code'));
    $this->typeName('Duplicate', 'duplicate');
    $page->fillField('code', 'N1');
    $page->pressButton('Save');
    $this->assertTrue($assert->waitForText('Another location already uses the code N1.'));
    // Typing a free code and saving again at once works.
    $page->fillField('code', 'D1');
    $page->pressButton('Save');
    $this->assertTrue($assert->waitForText('Saved the Duplicate location.'));
    $this->assertSame('D1', Location::load('duplicate')?->getCode());

    // Edit a location's code and Save at once.
    $this->drupalGet('/admin/commerce/config/live-data/locations/north_dc');
    $page->fillField('code', 'N2');
    $page->pressButton('Save');
    $this->assertTrue($assert->waitForText('Saved the North DC location.'));
    $this->assertSame('N2', Location::load('north_dc')->getCode());

    $this->drupalGet('/admin/commerce/config/live-data/locations/duplicate/delete');
    $page->pressButton('Delete');
    $this->assertTrue($assert->waitForText('has been deleted'));
    $this->assertNull(Location::load('duplicate'));
  }

  /**
   * Tests the settings form.
   */
  public function testSettingsForm(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_customer_key',
      'entity_type' => 'user',
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_customer_key',
      'entity_type' => 'user',
      'bundle' => 'user',
      'label' => 'Customer key',
    ])->save();
    $page = $this->getSession()->getPage();
    $assert = $this->assertSession();
    $this->drupalGet('/admin/commerce/config/live-data/settings');
    // The field list is hidden until the source asks for a field.
    $this->assertFalse($this->visible('field'));
    $page->selectFieldOption('source', 'field');
    $this->assertNotNull($assert->waitForElementVisible('css', '[name="field"]'));
    // Save at once, with no field chosen.
    $page->pressButton('Save configuration');
    $this->assertTrue($assert->waitForText('Select the user field that holds the customer key.'));

    $this->assertNotNull($assert->waitForElementVisible('css', '[name="field"]'));
    $page->selectFieldOption('field', 'field_customer_key');
    $page->fillField('anonymous_customer_key', 'WEB');
    $page->selectFieldOption('price_display', 'login');
    $this->openAllDetails();
    $page->fillField('batch_size', '25');
    $page->fillField('client_timeout', '8');
    $page->fillField('retention_days', '14');
    // The last edit, then Save at once.
    $page->fillField('fallback_interval', '120');
    $page->pressButton('Save configuration');
    $this->assertTrue($assert->waitForText('The configuration options have been saved.'));
    $settings = $this->config('commerce_live_data.settings');
    $this->assertSame('field', $settings->get('customer_key.source'));
    $this->assertSame('field_customer_key', $settings->get('customer_key.field'));
    $this->assertSame('WEB', $settings->get('anonymous.customer_key'));
    $this->assertSame('login', $settings->get('anonymous.price_display'));
    $this->assertSame(25, $settings->get('fragments.batch_size'));
    $this->assertSame(8, $settings->get('fragments.client_timeout'));
    $this->assertSame(120, $settings->get('logging.fallback_interval'));
    $this->assertSame(14, $this->config('remote_data_cache.settings')->get('statistics.retention_days'));

    // Back to the user ID: the field list hides again, and Save at once.
    $page->selectFieldOption('source', 'uid');
    $page->pressButton('Save configuration');
    $this->assertTrue($assert->waitForText('The configuration options have been saved.'));
    $this->container->get('config.factory')->reset('commerce_live_data.settings');
    $this->assertSame('uid', $this->config('commerce_live_data.settings')->get('customer_key.source'));
  }

  /**
   * Tests the status page, the circuit reset form and the test lookup form.
   */
  public function testStatusResetAndTestForms(): void {
    $provider = $this->createFakePriceProvider([['ACME-9', '7.25']], [
      'circuit' => ['threshold' => 1, 'cooldown' => 600],
    ]);
    $breaker = $this->container->get('remote_data_cache.circuit_breaker');
    $breaker->recordFailure($provider);
    $page = $this->getSession()->getPage();
    $assert = $this->assertSession();

    $this->drupalGet('/admin/commerce/config/live-data');
    $this->assertTrue($assert->waitForText('Open (calls skipped)'));

    $this->drupalGet($provider->toUrl('reset-circuit-form'));
    $page->pressButton('Reset circuit breaker');
    $this->assertTrue($assert->waitForText('The circuit breaker of ERP prices is closed.'));
    $this->assertSame(CircuitState::Closed, $breaker->getRecord($provider)['state']);

    // The lookup form: type, then Run lookup at once.
    $this->drupalGet($provider->toUrl('test-form'));
    $page->fillField('sku', 'ACME-9');
    $page->fillField('quantity', '2');
    $page->pressButton('Run lookup');
    $this->assertTrue($assert->waitForText('Price found'));
    $this->assertTrue($assert->waitForText('7.25 USD'));

    $page->fillField('sku', 'NOPE');
    $page->pressButton('Run lookup');
    $this->assertTrue($assert->waitForText('No price for this item'));

  }

  /**
   * Types a label and waits for the machine name a person would see.
   */
  protected function typeName(string $label, string $machine_name): void {
    $page = $this->getSession()->getPage();
    $page->fillField('label', $label);
    $element = $this->assertSession()->waitForElementVisible('css', '.machine-name-value');
    $this->assertNotNull($element);
    $this->assertSame($machine_name, $element->getText());
  }

  /**
   * Opens every closed details element, as a person clicking its summary.
   */
  protected function openAllDetails(): void {
    // One at a time: a click can move the others, and the list goes stale.
    for ($i = 0; $i < 10; $i++) {
      $summary = $this->getSession()->getPage()->find('css', 'details:not([open]) > summary');
      if (!$summary instanceof NodeElement || !$summary->isVisible()) {
        return;
      }
      $summary->click();
    }
  }

  /**
   * Whether a field is visible to a person.
   */
  protected function visible(string $name): bool {
    $field = $this->getSession()->getPage()->find('css', '[name="' . $name . '"]');
    return $field !== NULL && $field->isVisible();
  }

}
