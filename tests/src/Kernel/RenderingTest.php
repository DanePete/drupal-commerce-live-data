<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce_live_data\Entity\PriceProvider;
use Drupal\commerce_live_data\Hook\CommerceLiveDataRequirements;
use Drupal\commerce_live_data\LiveDataCache;
use Drupal\commerce_live_data\PageCache\LiveDataResponsePolicy;
use Drupal\commerce_live_data\Plugin\Field\FieldFormatter\LiveAvailabilityFormatter;
use Drupal\commerce_live_data\Plugin\Field\FieldFormatter\LivePriceFormatter;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\PageCache\ResponsePolicyInterface;
use Drupal\Core\Render\HtmlResponse;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests what product pages render: placeholders, never customer data.
 */
#[CoversClass(LivePriceFormatter::class)]
#[CoversClass(LiveAvailabilityFormatter::class)]
#[CoversClass(CommerceLiveDataRequirements::class)]
#[CoversClass(LiveDataResponsePolicy::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class RenderingTest extends LiveDataKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = ['system'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Tests that the page holds a placeholder that is the same for everyone.
   */
  public function testPagesHoldOnlyPlaceholders(): void {
    $variation = $this->createVariation('RN-1', '30.00');
    $this->createPriceProvider([['RN-1', '21.00']]);
    $this->createAvailabilityProvider([['RN-1', 'N1', '4']]);
    $this->setDisplay(['strategy' => 'htmx']);

    $alice = $this->createCustomer('alice');
    $this->container->get('current_user')->setAccount($alice);
    $build = $this->view($variation);
    $html = $this->renderHtml($build);
    $token = $variation->id() . '.p0s0';
    $this->assertStringContainsString('data-commerce-live-data-slot="' . $token . '"', $html);
    $this->assertStringContainsString('aria-busy="true"', $html);
    $this->assertStringContainsString('aria-live="polite"', $html);
    $this->assertStringContainsString('data-hx-request="{&quot;timeout&quot;:10000}"', $html);
    $this->assertStringContainsString('Loading your price', $html);
    $this->assertStringContainsString('data-commerce-live-data-slot="' . $variation->id() . '.aq10t0m0"', $html);
    // No price, live or catalog, and no customer cache context in the page.
    $this->assertStringNotContainsString('21.00', $html);
    $this->assertStringNotContainsString('30.00', $html);
    $contexts = CacheableMetadata::createFromRenderArray($build)->getCacheContexts();
    $this->assertNotContains('commerce_live_data_customer', $contexts);
    $this->assertNotContains('user', $contexts);
    $this->assertSame([], $this->container->get('state')->get('commerce_live_data_test.calls', []), 'Rendering the page called no provider.');

    // Another customer gets byte-identical markup.
    $this->container->get('current_user')->setAccount($this->createCustomer('bob'));
    $this->assertSame($html, $this->renderVariation($variation));
  }

  /**
   * Tests that anonymous visitors without a key are answered in the page.
   */
  public function testAnonymousInline(): void {
    $variation = $this->createVariation('RN-2', '30.00');
    $this->createPriceProvider([['RN-2', '21.00']]);
    $this->setDisplay(['strategy' => 'htmx']);
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());

    $html = $this->renderVariation($variation);
    $this->assertStringContainsString('$30.00', $html);
    $this->assertStringNotContainsString('data-commerce-live-data-slot', $html);

    $this->config('commerce_live_data.settings')->set('anonymous.price_display', 'login')->save();
    $html = $this->renderVariation($variation);
    $this->assertStringContainsString('Log in to see your price', $html);
    $this->assertStringNotContainsString('$30.00', $html);

    // With an anonymous key, anonymous visitors get a placeholder too.
    $this->config('commerce_live_data.settings')->set('anonymous.customer_key', 'WEB')->save();
    $this->newRequest();
    $this->assertStringContainsString('data-commerce-live-data-slot', $this->renderVariation($variation));
  }

  /**
   * Tests the placeholder strategy for signed-in visitors.
   */
  public function testPlaceholderStrategy(): void {
    $variation = $this->createVariation('RN-3', '30.00');
    $this->createPriceProvider([['RN-3', '21.00']]);
    $this->setDisplay(['strategy' => 'placeholder']);
    $customer = $this->createCustomer('cleo');
    $this->container->get('current_user')->setAccount($customer);
    $build = $this->view($variation);
    $html = $this->renderHtml($build);
    // Rendered in the response for the signed-in visitor.
    $this->assertStringContainsString('$21.00', $html);
    $this->assertStringNotContainsString('data-commerce-live-data-slot', $html);

    // Anonymous visitors still get the cache-safe placeholder.
    $this->config('commerce_live_data.settings')->set('anonymous.customer_key', 'WEB')->save();
    $this->newRequest();
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $this->assertStringContainsString('data-commerce-live-data-slot', $this->renderVariation($variation));
  }

  /**
   * Tests that without a provider the formatter is the default formatter.
   */
  public function testNoProvider(): void {
    $variation = $this->createVariation('RN-4', '30.00');
    $this->setDisplay(['strategy' => 'htmx']);
    $this->container->get('current_user')->setAccount($this->createCustomer('dot'));
    $build = $this->view($variation);
    $html = $this->renderHtml($build);
    $this->assertStringContainsString('$30.00', $html);
    $this->assertStringNotContainsString('data-commerce-live-data-slot', $html);
    $this->assertContains('config:commerce_live_price_provider_list', CacheableMetadata::createFromRenderArray($build)->getCacheTags(), 'Adding a provider later invalidates the page.');
  }

  /**
   * Tests the guard on Commerce's calculated price formatter.
   */
  public function testCalculatedFormatterGetsCustomerContext(): void {
    $variation = $this->createVariation('RN-5', '30.00');
    $this->createPriceProvider([['RN-5', '21.00']]);
    $this->setDisplay([]);
    EntityViewDisplay::load('commerce_product_variation.default.default')
      ?->setComponent('price', ['type' => 'commerce_price_calculated', 'settings' => []])
        ->save();
    $this->container->get('current_user')->setAccount($this->createCustomer('eve'));
    $build = $this->view($variation);
    $this->renderHtml($build);
    $metadata = CacheableMetadata::createFromRenderArray($build['price']);
    $this->assertContains('commerce_live_data_customer', $metadata->getCacheContexts());
    $this->assertLessThanOrEqual(300, $metadata->getCacheMaxAge());

    // The status report recommends the Live price formatter.
    $requirements = $this->requirements()->runtime();
    $this->assertSame(RequirementSeverity::Warning, $requirements['commerce_live_data_formatter']['severity']);
    $this->assertStringContainsString('commerce_product_variation.default.default', (string) $requirements['commerce_live_data_formatter']['description']);
  }

  /**
   * Tests that the Calculated formatter never caches a fallback price.
   *
   * A catalog price shown during an outage would otherwise be cached for the
   * provider's full lifetime after the ERP recovered.
   */
  public function testCalculatedFormatterNeverCachesFallbacks(): void {
    $variation = $this->createVariation('RN-7', '30.00');
    $this->createPriceProvider([['RN-7', '21.00']], ['ttl' => ['positive' => 300, 'negative' => 300]]);
    \Drupal::state()->set('commerce_live_data_test.price_failure', TRUE);
    $this->setDisplay([]);
    EntityViewDisplay::load('commerce_product_variation.default.default')
      ?->setComponent('price', ['type' => 'commerce_price_calculated', 'settings' => []])
        ->save();
    $this->container->get('current_user')->setAccount($this->createCustomer('fred'));
    $build = $this->view($variation);
    $this->assertStringContainsString('$30.00', $this->renderHtml($build));
    $this->assertSame(0, CacheableMetadata::createFromRenderArray($build['price'])->getCacheMaxAge());
  }

  /**
   * Tests the warning for a customer key field customers can edit.
   *
   * A customer who can type an account number into their own account form
   * can price themselves as another account, and see its prices.
   */
  public function testEditableCustomerKeyFieldWarning(): void {
    FieldStorageConfig::create(['field_name' => 'field_account_number', 'entity_type' => 'user', 'type' => 'string'])->save();
    FieldConfig::create([
      'field_name' => 'field_account_number',
      'entity_type' => 'user',
      'bundle' => 'user',
      'label' => 'Account number',
    ])->save();
    $this->config('commerce_live_data.settings')
      ->set('customer_key.source', 'field')
      ->set('customer_key.field', 'field_account_number')
      ->save();
    $this->createPriceProvider([]);
    $this->container->get('commerce_live_data.provider_repository')->reset();
    $display = EntityFormDisplay::load('user.user.default') ?? EntityFormDisplay::create([
      'targetEntityType' => 'user',
      'bundle' => 'user',
      'mode' => 'default',
      'status' => TRUE,
    ]);
    $display->removeComponent('field_account_number')->save();
    $this->assertArrayNotHasKey('commerce_live_data_customer_key_field', $this->requirements()->runtime());

    $display->setComponent('field_account_number', ['type' => 'string_textfield'])->save();
    $requirements = $this->requirements()->runtime();
    $this->assertSame(RequirementSeverity::Warning, $requirements['commerce_live_data_customer_key_field']['severity']);
  }

  /**
   * Tests that inline live prices keep anonymous pages out of the page cache.
   *
   * The internal page cache ignores max-age, so an anonymous page with a
   * live price rendered inline would be served long after the price
   * changed. Pages built with this module's formatters hold placeholders
   * only, and stay cacheable.
   */
  public function testInlineLivePricesAreNotPageCached(): void {
    $variation = $this->createVariation('RN-6', '30.00');
    $provider = $this->createPriceProvider([['RN-6', '21.00']]);
    $provider->setVariesByCustomer(FALSE)->save();
    $policy = new LiveDataResponsePolicy();
    $request = Request::create('/product/1');
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());

    $this->setDisplay(['strategy' => 'htmx']);
    $build = $this->view($variation);
    $this->renderHtml($build);
    $this->assertNull($policy->check($this->response($build), $request), 'A page of placeholders may be page cached.');

    EntityViewDisplay::load('commerce_product_variation.default.default')
      ?->setComponent('price', ['type' => 'commerce_price_calculated', 'settings' => []])
        ->save();
    $build = $this->view($variation);
    $html = $this->renderHtml($build);
    $this->assertStringContainsString('$21.00', $html, 'The shared live price is rendered inline.');
    $metadata = CacheableMetadata::createFromRenderArray($build);
    $this->assertContains(LiveDataCache::kindTag(ProviderKind::Price), $metadata->getCacheTags());
    $this->assertSame(ResponsePolicyInterface::DENY, $policy->check($this->response($build), $request), 'A page with an inline live price is not page cached.');

    // A visitor who cannot be priced live sees the catalog price, and that
    // page may be cached.
    $provider->setVariesByCustomer(TRUE)->save();
    $build = $this->view($variation);
    $html = $this->renderHtml($build);
    $this->assertStringContainsString('$30.00', $html);
    $this->assertNull($policy->check($this->response($build), $request));
  }

  /**
   * Builds a cacheable response carrying a render array's metadata.
   *
   * @param array<string, mixed> $build
   *   The rendered build.
   */
  protected function response(array $build): HtmlResponse {
    $response = new HtmlResponse('');
    $response->addCacheableDependency(CacheableMetadata::createFromRenderArray($build));
    return $response;
  }

  /**
   * Tests the status report entries for configuration and circuits.
   */
  public function testRequirements(): void {
    $requirements = $this->requirements();
    $this->assertSame(RequirementSeverity::Info, $requirements->runtime()['commerce_live_data_providers']['severity']);

    $provider = $this->createPriceProvider([]);
    $this->container->get('commerce_live_data.provider_repository')->reset();
    $result = $requirements->runtime();
    $this->assertSame(RequirementSeverity::OK, $result['commerce_live_data_configuration']['severity']);
    $this->assertSame(RequirementSeverity::OK, $result['commerce_live_data_circuits']['severity']);

    $provider->setCircuitPolicy(1, 60)->save();
    $this->container->get('remote_data_cache.circuit_breaker')->recordFailure($provider);
    $this->assertSame(RequirementSeverity::Warning, $requirements->runtime()['commerce_live_data_circuits']['severity']);

    PriceProvider::create([
      'id' => 'unconfigured',
      'label' => 'Unconfigured',
      'plugin' => 'http_json',
      'configuration' => [
        'endpoint' => '',
        'auth_type' => 'bearer',
        'auth_key' => '',
        'auth_header' => 'X-Api-Key',
        'connect_timeout' => 1.0,
        'timeout' => 2.5,
        'max_response_bytes' => 1048576,
        'batch_size' => 50,
        'allow_private_network' => FALSE,
        'allow_http' => FALSE,
      ],
    ])->save();
    $result = $requirements->runtime();
    $this->assertSame(RequirementSeverity::Error, $result['commerce_live_data_configuration']['severity']);
    $items = array_map('strval', $result['commerce_live_data_configuration']['description']['#items']);
    $this->assertStringContainsString('No endpoint URL is configured.', implode(' ', $items));
    $this->assertStringContainsString('The authentication key is missing.', implode(' ', $items));
  }

  /**
   * Returns the requirements hook service.
   */
  protected function requirements(): CommerceLiveDataRequirements {
    $requirements = $this->container->get(CommerceLiveDataRequirements::class);
    $this->assertInstanceOf(CommerceLiveDataRequirements::class, $requirements);
    return $requirements;
  }

  /**
   * Places the live formatters in the default variation display.
   *
   * @param array<string, mixed> $settings
   *   Settings for both formatters.
   */
  protected function setDisplay(array $settings): void {
    $display = EntityViewDisplay::load('commerce_product_variation.default.default') ?? EntityViewDisplay::create([
      'targetEntityType' => 'commerce_product_variation',
      'bundle' => 'default',
      'mode' => 'default',
      'status' => TRUE,
    ]);
    $display->setComponent('price', ['type' => 'commerce_live_data_price', 'settings' => $settings])
      ->setComponent('live_availability', ['type' => 'commerce_live_data_availability', 'settings' => $settings])
      ->save();
  }

  /**
   * Builds a variation's default view.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function view(ProductVariationInterface $variation): array {
    $this->container->get('entity_type.manager')->getViewBuilder('commerce_product_variation')->resetCache();
    return $this->container->get('entity_type.manager')->getViewBuilder('commerce_product_variation')->view($variation, 'default');
  }

  /**
   * Builds and renders a variation's default view.
   */
  protected function renderVariation(ProductVariationInterface $variation): string {
    $build = $this->view($variation);
    return $this->renderHtml($build);
  }

  /**
   * Renders a build, replacing placeholders, as the final response would.
   *
   * @param array<mixed> $build
   *   The render array.
   */
  protected function renderHtml(array &$build): string {
    return (string) $this->container->get('renderer')->renderRoot($build);
  }

}
