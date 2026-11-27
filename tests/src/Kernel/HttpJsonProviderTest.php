<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce_live_data\Entity\AvailabilityProvider;
use Drupal\commerce_live_data\Entity\PriceProvider;
use Drupal\commerce_live_data\Event\HttpRequestEvent;
use Drupal\commerce_live_data\Event\HttpResponseEvent;
use Drupal\commerce_live_data\Event\LiveDataEvents;
use Drupal\commerce_live_data\Lookup\PriceLookup;
use Drupal\commerce_live_data\LookupPurpose;
use Drupal\commerce_live_data\LookupStatus;
use Drupal\commerce_live_data\Plugin\Commerce\LiveAvailabilityProvider\HttpJsonAvailabilityProvider;
use Drupal\commerce_live_data\Plugin\Commerce\LivePriceProvider\HttpJsonPriceProvider;
use Drupal\commerce_live_data\Render\FragmentToken;
use Drupal\commerce_live_data_test\EventSubscriber\CurrencySwitcher;
use Drupal\commerce_price\Calculator;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Form\FormState;
use Drupal\Core\Http\ClientFactory;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\key\Entity\Key;
use Drupal\remote_data_cache\FailureReason;
use Drupal\remote_data_cache\Http\JsonHttpClient;
use Drupal\Tests\commerce_live_data\StaticHostResolver;
use Drupal\user\UserInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\RequestInterface;

/**
 * Tests the reference HTTP JSON providers against mocked HTTP.
 *
 * No request leaves the process: Guzzle's MockHandler answers, and host
 * names resolve from a fixed table.
 */
#[CoversClass(HttpJsonPriceProvider::class)]
#[CoversClass(HttpJsonAvailabilityProvider::class)]
#[CoversClass(JsonHttpClient::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class HttpJsonProviderTest extends LiveDataKernelTestBase {

  /**
   * The mocked responses.
   */
  protected MockHandler $mock;

  /**
   * The requests sent, with their options.
   *
   * @var \ArrayObject<array-key, mixed>
   */
  protected \ArrayObject $history;

  /**
   * The customer.
   */
  protected UserInterface $customer;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('remote_data_cache.host_resolver', StaticHostResolver::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    StaticHostResolver::$hosts = [
      'erp.example.test' => ['11.22.33.44'],
      'intranet.example.test' => ['10.20.30.40'],
      'mixed.example.test' => ['11.22.33.45', '127.0.0.1'],
    ];
    $history = new \ArrayObject();
    $this->mock = new MockHandler();
    $stack = HandlerStack::create($this->mock);
    $stack->push(Middleware::history($history));
    assert($history instanceof \ArrayObject);
    $this->history = $history;
    $this->container->set('http_client_factory', new ClientFactory($stack));
    Key::create([
      'id' => 'erp_token',
      'label' => 'ERP token',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => 'token-abc-123'],
      'key_input' => 'text_field',
    ])->save();
    $this->customer = $this->createCustomer('vera');
  }

  /**
   * Tests the request body, headers, limits and the parsed prices.
   */
  public function testPriceRequestAndResponse(): void {
    $first = $this->createVariation('HJ-1', '10.00');
    $second = $this->createVariation('HJ-2', '20.00');
    $this->httpPriceProvider();
    $rows = [
      ['id' => '1', 'found' => TRUE, 'amount' => '8.40', 'currency' => 'USD'],
      ['id' => '2', 'found' => FALSE],
    ];
    $this->mock->append($this->json(['items' => $rows]));

    $prices = $this->container->get('commerce_live_data.price_manager');
    $prices->prefetch([[$first, '3', $this->customer, $this->store], [$second, '1', $this->customer, $this->store]], LookupPurpose::Transaction);
    $this->assertEquals(new Price('8.40', 'USD'), $prices->lookup($first, '3', $this->customer, $this->store, LookupPurpose::Transaction)->price);
    $this->assertSame(LookupStatus::NotFound, $prices->lookup($second, '1', $this->customer, $this->store, LookupPurpose::Transaction)->status);

    $this->assertCount(1, $this->history, 'Both items went in one request.');
    $request = $this->sent(0);
    $options = $this->sentOptions(0);
    $this->assertSame('POST', $request->getMethod());
    $this->assertSame('https://erp.example.test/prices', (string) $request->getUri());
    $this->assertSame('Bearer token-abc-123', $request->getHeaderLine('Authorization'));
    $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
    $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $request->getHeaderLine('X-Request-Id'));
    $this->assertSame([
      'type' => 'price',
      'customer' => (string) $this->customer->id(),
      'store' => $this->store->uuid(),
      'currency' => 'USD',
      'items' => [
        ['id' => '1', 'sku' => 'HJ-1', 'quantity' => '3'],
        ['id' => '2', 'sku' => 'HJ-2', 'quantity' => '1'],
      ],
    ], json_decode((string) $request->getBody(), TRUE));

    // Hard, short limits on every call.
    $this->assertSame(1.0, $options['connect_timeout']);
    $this->assertSame(2.5, $options['timeout']);
    $this->assertFalse($options['allow_redirects']);
    $this->assertFalse($options['http_errors']);
    // The connection is pinned to the address the guard checked.
    $this->assertSame(['erp.example.test:443:11.22.33.44'], $options['curl'][CURLOPT_RESOLVE]);
  }

  /**
   * Tests that a call made while rendering an anonymous page is bounded.
   *
   * Anonymous pages are what the internal page cache serves, and a miss
   * renders the page on the request's critical path: Commerce's calculated
   * price formatter resolves the price right there. The call it makes must
   * carry a hard connect timeout and a hard total timeout, and with no
   * timeouts configured at all the short defaults apply.
   */
  public function testAnonymousPageRenderCallIsBounded(): void {
    $variation = $this->createVariation('HJ-PC', '10.00');
    $provider = $this->httpPriceProvider();
    $configuration = $provider->getPluginConfiguration();
    unset($configuration['connect_timeout'], $configuration['timeout']);
    $provider->setPluginConfiguration($configuration)->setVariesByCustomer(FALSE)->save();
    $this->mock->append($this->json([
      'items' => [['id' => (string) $variation->id(), 'found' => TRUE, 'amount' => '7.77', 'currency' => 'USD']],
    ]));
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());

    $build = $variation->get('price')->view(['type' => 'commerce_price_calculated']);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('7.77', $html, 'The price was resolved during the render.');
    $this->assertCount(1, $this->history);
    $options = $this->sentOptions(0);
    foreach (['connect_timeout', 'timeout', 'read_timeout'] as $option) {
      $this->assertIsFloat($options[$option] ?? NULL, $option . ' is always set.');
      $this->assertGreaterThan(0.0, $options[$option], $option . ' is never "wait forever".');
      $this->assertLessThanOrEqual(JsonHttpClient::MAX_TIMEOUT, $options[$option]);
    }
    $this->assertSame(1.0, $options['connect_timeout']);
    $this->assertSame(2.5, $options['timeout']);
  }

  /**
   * Tests that the configured timeouts reach the request, capped at 10 s.
   */
  public function testTimeoutsAreCapped(): void {
    $variation = $this->createVariation('HJ-3', '10.00');
    $this->httpPriceProvider(['connect_timeout' => 0.5, 'timeout' => 60.0]);
    $this->mock->append($this->json(['items' => []]));
    $this->transaction($variation);
    $this->assertSame(0.5, $this->sentOptions(0)['connect_timeout']);
    $this->assertSame(JsonHttpClient::MAX_TIMEOUT, $this->sentOptions(0)['timeout']);
  }

  /**
   * Tests how failures are classified.
   *
   * @param string $case
   *   The failure case, see failureAnswer().
   * @param \Drupal\remote_data_cache\FailureReason $reason
   *   The expected reason.
   */
  #[DataProvider('failureProvider')]
  public function testFailures(string $case, FailureReason $reason): void {
    $variation = $this->createVariation('HJ-4', '10.00');
    $provider = $this->httpPriceProvider();
    $this->mock->append($this->failureAnswer($case));
    $lookup = $this->transaction($variation);
    $this->assertSame(LookupStatus::Failed, $lookup->status);
    $this->assertSame($reason, $lookup->reason);
    $this->assertNull($lookup->price, 'No live price on failure.');
    $this->assertSame(1, $this->container->get('remote_data_cache.circuit_breaker')->getRecord($provider)['failures']);
    $health = $this->container->get('remote_data_cache.health')->get($provider->getSourceKey());
    $this->assertSame($reason->value, $health['last_reason']);
    // Failure details never echo the response body.
    $this->assertStringNotContainsString('SECRET-BODY', (string) $health['last_detail']);
  }

  /**
   * Provides failure cases and the reasons they must be classified as.
   *
   * @return array<string, array{0: string, 1: \Drupal\remote_data_cache\FailureReason}>
   *   The cases.
   */
  public static function failureProvider(): array {
    return [
      'timeout' => ['timeout', FailureReason::Timeout],
      'connection refused' => ['refused', FailureReason::Connection],
      'server error' => ['503', FailureReason::HttpStatus],
      'unauthorized' => ['401', FailureReason::HttpStatus],
      'redirect not followed' => ['302', FailureReason::HttpStatus],
      'not json' => ['html', FailureReason::InvalidResponse],
      'malformed json' => ['malformed', FailureReason::InvalidResponse],
      'no items' => ['no_items', FailureReason::InvalidResponse],
      'item without id' => ['no_id', FailureReason::InvalidResponse],
      'negative amount' => ['negative', FailureReason::InvalidResponse],
      'amount with exponent' => ['exponent', FailureReason::InvalidResponse],
      'bad currency' => ['currency', FailureReason::InvalidResponse],
      'declared too large' => ['declared_large', FailureReason::InvalidResponse],
      'actually too large' => ['large', FailureReason::InvalidResponse],
    ];
  }

  /**
   * Builds the exception Guzzle's cURL handler throws, on Guzzle 7 and 8.
   *
   * Guzzle 7 carries the cURL error number in the exception's handler
   * context; Guzzle 8 has no context and uses a timeout subclass instead.
   */
  protected function transportFailure(string $message, int $errno, Request $request): \Throwable {
    $timeout_class = 'GuzzleHttp\\Exception\\ConnectTimeoutException';
    if ($errno === 28 && class_exists($timeout_class)) {
      return new $timeout_class($message, $request);
    }
    $parameters = (new \ReflectionClass(ConnectException::class))->getConstructor()?->getNumberOfParameters() ?? 0;
    $arguments = $parameters >= 4 ? [$message, $request, NULL, ['errno' => $errno]] : [$message, $request];
    return new ConnectException(...$arguments);
  }

  /**
   * Builds the mocked answer for a failure case.
   */
  protected function failureAnswer(string $case): Response|\Throwable {
    $json = ['Content-Type' => 'application/json'];
    $request = new Request('POST', 'https://erp.example.test/prices');
    return match ($case) {
      'timeout' => $this->transportFailure('cURL error 28: Operation timed out after 2500 milliseconds', 28, $request),
      'refused' => $this->transportFailure('cURL error 7: Failed to connect', 7, $request),
      '503' => new Response(503, $json, '{"error":"SECRET-BODY"}'),
      '401' => new Response(401, $json, '{}'),
      '302' => new Response(302, ['Location' => 'http://169.254.169.254/'], ''),
      'html' => new Response(200, ['Content-Type' => 'text/html'], '<html>SECRET-BODY</html>'),
      'malformed' => new Response(200, $json, '{"items": [SECRET-BODY'),
      'no_items' => new Response(200, $json, '{"prices": []}'),
      'no_id' => new Response(200, $json, '{"items": [{"amount": "1.00", "currency": "USD"}]}'),
      'negative' => new Response(200, $json, '{"items": [{"id": "1", "amount": "-5.00", "currency": "USD"}]}'),
      'exponent' => new Response(200, $json, '{"items": [{"id": "1", "amount": "1e3", "currency": "USD"}]}'),
      'currency' => new Response(200, $json, '{"items": [{"id": "1", "amount": "5.00", "currency": "DOLLARS"}]}'),
      'declared_large' => new Response(200, $json + ['Content-Length' => '99999999'], '{"items": []}'),
      'large' => new Response(200, $json, '{"items": [], "pad": "' . str_repeat('x', 1100000) . '"}'),
      default => throw new \LogicException('Unknown case ' . $case),
    };
  }

  /**
   * Tests that a wrong currency in a valid response is never used.
   */
  public function testCurrencyMismatch(): void {
    $variation = $this->createVariation('HJ-5', '10.00');
    $this->httpPriceProvider();
    $this->mock->append($this->json(['items' => [['id' => '1', 'amount' => '5.00', 'currency' => 'EUR']]]));
    $lookup = $this->transaction($variation);
    $this->assertSame(LookupStatus::Failed, $lookup->status);
    $this->assertSame(FailureReason::InvalidResponse, $lookup->reason);
  }

  /**
   * Tests a multi-currency store: each customer priced in their currency.
   *
   * A PRICE_CURRENCY subscriber (the test module's, standing in for a
   * currency resolver) prices one customer in euros. The request says so,
   * the answer must be in euros, answers are cached per currency, and
   * fragments vary by the subscriber's cache context.
   */
  public function testMultiCurrency(): void {
    $this->container->get('commerce_price.currency_importer')->import('EUR');
    $variation = $this->createVariation('HJ-MC', '10.00');
    $this->httpPriceProvider();
    $euro_customer = $this->createCustomer('wim');
    \Drupal::state()->set(CurrencySwitcher::KEY, [(string) $euro_customer->id() => 'EUR']);
    $id = (string) $variation->id();
    $this->mock->append(
      $this->json(['items' => [['id' => $id, 'found' => TRUE, 'amount' => '8.10', 'currency' => 'EUR']]]),
      $this->json(['items' => [['id' => $id, 'found' => TRUE, 'amount' => '9.30', 'currency' => 'USD']]]),
      $this->json(['items' => [['id' => $id, 'found' => TRUE, 'amount' => '9.30', 'currency' => 'USD']]]),
    );
    $prices = $this->container->get('commerce_live_data.price_manager');

    $euro = $prices->lookup($variation, '1', $euro_customer, $this->store, LookupPurpose::Display);
    $this->assertEquals(new Price('8.10', 'EUR'), $euro->price);
    $this->assertSame('EUR', json_decode((string) $this->sent(0)->getBody(), TRUE)['currency']);
    $dollar = $prices->lookup($variation, '1', $this->customer, $this->store, LookupPurpose::Display);
    $this->assertEquals(new Price('9.30', 'USD'), $dollar->price);
    $this->assertSame('USD', json_decode((string) $this->sent(1)->getBody(), TRUE)['currency']);
    $this->assertNotSame(
      $prices->getLookupId($variation, '1', $euro_customer, $this->store),
      $prices->getLookupId($variation, '1', $this->customer, $this->store),
      'Answers are cached per currency.',
    );

    // A dollar answer to a euro request is never shown or charged.
    $this->newRequest();
    $wrong = $prices->lookup($variation, '1', $euro_customer, $this->store, LookupPurpose::Transaction);
    $this->assertSame(FailureReason::InvalidResponse, $wrong->reason);

    // The fragment varies by what the currency depends on.
    $this->newRequest();
    $build = $this->container->get('commerce_live_data.fragment_builder')->build($variation, FragmentToken::price((int) $variation->id(), FALSE, 'symbol', TRUE), $this->customer, $this->store);
    $this->assertContains('user', $build['#cache']['contexts'] ?? []);
  }

  /**
   * Tests the SSRF guard on the configured endpoint.
   */
  public function testPrivateAddressesAreRefused(): void {
    $variation = $this->createVariation('HJ-6', '10.00');
    $refused = [
      'https://intranet.example.test/prices',
      'https://mixed.example.test/prices',
      'https://127.0.0.1/prices',
      'https://[::1]/prices',
      'https://169.254.169.254/latest',
    ];
    foreach ($refused as $endpoint) {
      $this->newRequest();
      $provider = $this->httpPriceProvider(['endpoint' => $endpoint]);
      $lookup = $this->transaction($variation);
      $this->assertSame(FailureReason::Configuration, $lookup->reason, $endpoint);
      $provider->delete();
    }
    $this->assertCount(0, $this->history, 'No request was sent to a refused address.');

    // Allowed explicitly, a private network endpoint is called.
    $this->newRequest();
    $this->httpPriceProvider(['endpoint' => 'https://intranet.example.test/prices', 'allow_private_network' => TRUE]);
    $this->mock->append($this->json(['items' => [['id' => '1', 'amount' => '4.00', 'currency' => 'USD']]]));
    $this->assertEquals(new Price('4.00', 'USD'), $this->transaction($variation)->price);
    $this->assertSame(['intranet.example.test:443:10.20.30.40'], $this->sentOptions(0)['curl'][CURLOPT_RESOLVE]);
  }

  /**
   * Tests that plain http is refused unless allowed.
   */
  public function testHttpNeedsOptIn(): void {
    $variation = $this->createVariation('HJ-7', '10.00');
    $provider = $this->httpPriceProvider(['endpoint' => 'http://erp.example.test/prices']);
    $this->assertSame(FailureReason::Configuration, $this->transaction($variation)->reason);
    $this->assertNotEmpty($provider->getPlugin()->checkConfiguration());

    $provider->delete();
    $this->newRequest();
    $this->httpPriceProvider(['endpoint' => 'http://erp.example.test/prices', 'allow_http' => TRUE]);
    $this->mock->append($this->json(['items' => [['id' => '1', 'amount' => '6.00', 'currency' => 'USD']]]));
    $this->assertEquals(new Price('6.00', 'USD'), $this->transaction($variation)->price);
    $this->assertSame(['erp.example.test:80:11.22.33.44'], $this->sentOptions(0)['curl'][CURLOPT_RESOLVE]);
  }

  /**
   * Tests the header and basic authentication variants and a missing key.
   */
  public function testAuthentication(): void {
    $variation = $this->createVariation('HJ-8', '10.00');
    $answer = ['items' => [['id' => '1', 'amount' => '1.00', 'currency' => 'USD']]];

    $provider = $this->httpPriceProvider(['auth_type' => 'header', 'auth_header' => 'X-Erp-Key']);
    $this->mock->append($this->json($answer));
    $this->transaction($variation);
    $this->assertSame('token-abc-123', $this->sent(0)->getHeaderLine('X-Erp-Key'));
    $this->assertFalse($this->sent(0)->hasHeader('Authorization'));

    $provider->delete();
    Key::create([
      'id' => 'erp_basic',
      'label' => 'ERP basic',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => 'shop:pa55word'],
      'key_input' => 'text_field',
    ])->save();
    $this->newRequest();
    $this->httpPriceProvider(['auth_type' => 'basic', 'auth_key' => 'erp_basic']);
    $this->mock->append($this->json($answer));
    $this->transaction($variation);
    $this->assertSame('Basic ' . base64_encode('shop:pa55word'), $this->sent(1)->getHeaderLine('Authorization'));

    PriceProvider::load('erp_prices')?->delete();
    $this->newRequest();
    $this->httpPriceProvider(['auth_key' => 'does_not_exist']);
    $this->assertSame(FailureReason::Configuration, $this->transaction($variation)->reason);
    $this->assertCount(2, $this->history, 'No unauthenticated request was sent.');
  }

  /**
   * Tests authentication by a query parameter taken from a key.
   *
   * Some ERP APIs take the key in the query string. It is added at request
   * time, so the endpoint URL (exported configuration) never holds it, and
   * an endpoint URL that does hold a credential is refused.
   */
  public function testQueryAuthentication(): void {
    $variation = $this->createVariation('HJ-Q', '10.00');
    $provider = $this->httpPriceProvider([
      'endpoint' => 'https://erp.example.test/prices?company=acme',
      'auth_type' => 'query',
      'auth_header' => 'api_key',
    ]);
    $this->mock->append($this->json(['items' => [['id' => '1', 'amount' => '4.00', 'currency' => 'USD']]]));
    $this->assertEquals(new Price('4.00', 'USD'), $this->transaction($variation)->price);
    $this->assertSame('company=acme&api_key=token-abc-123', $this->sent(0)->getUri()->getQuery());
    $this->assertFalse($this->sent(0)->hasHeader('Authorization'));
    $this->assertStringNotContainsString('token-abc-123', json_encode($provider->getPluginConfiguration(), JSON_THROW_ON_ERROR));

    foreach (['ApiKey', 'api_key', 'access_token', 'signature'] as $name) {
      $form = [];
      $form_state = new FormState();
      $form_state->setValues($this->httpConfiguration(['endpoint' => 'https://erp.example.test/prices?' . $name . '=abc']));
      $provider->getPlugin()->validateConfigurationForm($form, $form_state);
      $this->assertArrayHasKey('endpoint', $form_state->getErrors(), $name . ' is refused in the URL.');
    }
    $form = [];
    $form_state = new FormState();
    $form_state->setValues($this->httpConfiguration(['endpoint' => 'https://erp.example.test/prices?company=acme']));
    $provider->getPlugin()->validateConfigurationForm($form, $form_state);
    $this->assertArrayNotHasKey('endpoint', $form_state->getErrors());
  }

  /**
   * Tests that authentication wins whatever letter case a subscriber uses.
   */
  public function testAuthenticationHeaderCase(): void {
    $variation = $this->createVariation('HJ-C', '10.00');
    $this->httpPriceProvider();
    $this->container->get('event_dispatcher')->addListener(LiveDataEvents::HTTP_REQUEST, static function (HttpRequestEvent $event): void {
      $event->setHeader('authorization', 'Bearer forged');
    });
    $this->mock->append($this->json(['items' => [['id' => '1', 'amount' => '4.00', 'currency' => 'USD']]]));
    $this->transaction($variation);
    $this->assertSame(['Bearer token-abc-123'], $this->sent(0)->getHeader('Authorization'));
  }

  /**
   * Tests that prices are rounded to the currency unless that is turned off.
   *
   * Commerce rounds each line total, not the unit price: an unrounded 19.994
   * reads as $19.99, but three of them would cost $59.98, not $59.97.
   */
  public function testRounding(): void {
    $variation = $this->createVariation('HJ-R', '30.00');
    $provider = $this->httpPriceProvider();
    $answer = ['items' => [['id' => '1', 'amount' => '19.994', 'currency' => 'USD']]];
    $this->mock->append($this->json($answer));
    $this->assertSame('19.99', Calculator::trim((string) $this->transaction($variation)->price?->getNumber()));

    $provider->setRoundPrices(FALSE)->save();
    $this->newRequest();
    $this->mock->append($this->json($answer));
    $this->assertSame('19.994', Calculator::trim((string) $this->transaction($variation)->price?->getNumber()));
  }

  /**
   * Tests adapting the request and response through events.
   */
  public function testHttpEvents(): void {
    $variation = $this->createVariation('HJ-9', '10.00');
    $this->httpPriceProvider();
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(LiveDataEvents::HTTP_REQUEST, static function (HttpRequestEvent $event): void {
      $body = $event->getBody();
      $body['account'] = $body['customer'];
      $event->setBody($body);
      $event->setHeader('X-Tenant', 'northwind');
      // Authentication cannot be overridden.
      $event->setHeader('Authorization', 'Bearer forged');
    });
    $dispatcher->addListener(LiveDataEvents::HTTP_RESPONSE, static function (HttpResponseEvent $event): void {
      // The ERP answers {"lines": [...]} with "net" amounts.
      $items = [];
      foreach ($event->getData()['lines'] ?? [] as $line) {
        $items[] = ['id' => $line['ref'], 'amount' => $line['net'], 'currency' => 'USD'];
      }
      $event->setData(['items' => $items]);
    });
    $this->mock->append($this->json(['lines' => [['ref' => '1', 'net' => '3.33']]]));
    $this->assertEquals(new Price('3.33', 'USD'), $this->transaction($variation)->price);
    $request = $this->sent(0);
    $this->assertSame('northwind', $request->getHeaderLine('X-Tenant'));
    $this->assertSame('Bearer token-abc-123', $request->getHeaderLine('Authorization'));
    $this->assertSame((string) $this->customer->id(), json_decode((string) $request->getBody(), TRUE)['account']);
  }

  /**
   * Tests the availability provider's request and parsing.
   */
  public function testAvailability(): void {
    $variation = $this->createVariation('HJ-10', '10.00');
    AvailabilityProvider::create([
      'id' => 'erp_stock',
      'label' => 'ERP stock',
      'plugin' => 'http_json',
      'configuration' => $this->httpConfiguration(['endpoint' => 'https://erp.example.test/availability']),
    ])->save();
    $locations = [
      ['code' => 'north', 'available' => 12],
      ['code' => 'south', 'available' => '2.5'],
      ['code' => 'west', 'available' => -3],
    ];
    $item = ['id' => '1', 'backorderable' => TRUE, 'locations' => $locations];
    $this->mock->append($this->json(['items' => [$item]]));
    $lookup = $this->container->get('commerce_live_data.availability_manager')->lookup($variation, $this->customer, $this->store);
    $this->assertSame(LookupStatus::Found, $lookup->status);
    $response = $lookup->response;
    $this->assertNotNull($response);
    $this->assertSame(['north' => '12', 'south' => '2.5', 'west' => '0'], $response->quantities);
    $this->assertTrue($response->backorderable);
    $this->assertSame('14.5', $response->total());
    $body = json_decode((string) $this->sent(0)->getBody(), TRUE);
    // Availability is shared by default: no customer is sent.
    $this->assertNull($body['customer']);
    $this->assertSame([['id' => '1', 'sku' => 'HJ-10']], $body['items']);
  }

  /**
   * Tests that malformed availability fails the call.
   */
  public function testMalformedAvailability(): void {
    $variation = $this->createVariation('HJ-11', '10.00');
    AvailabilityProvider::create([
      'id' => 'erp_stock',
      'label' => 'ERP stock',
      'plugin' => 'http_json',
      'configuration' => $this->httpConfiguration(['endpoint' => 'https://erp.example.test/availability']),
    ])->save();
    $item = ['id' => '1', 'locations' => [['code' => 'north', 'available' => 'lots']]];
    $this->mock->append($this->json(['items' => [$item]]));
    $lookup = $this->container->get('commerce_live_data.availability_manager')->lookup($variation, $this->customer, $this->store);
    $this->assertSame(LookupStatus::Failed, $lookup->status);
    $this->assertSame(FailureReason::InvalidResponse, $lookup->reason);
  }

  /**
   * Tests that deleting the key disables the provider instead of deleting it.
   */
  public function testKeyDeletionDisablesProvider(): void {
    $provider = $this->httpPriceProvider();
    $this->assertContains('key.key.erp_token', $provider->getDependencies()['config']);
    Key::load('erp_token')?->delete();
    $reloaded = PriceProvider::load('erp_prices');
    $this->assertNotNull($reloaded);
    $this->assertFalse($reloaded->status());
    $this->assertSame('', $reloaded->getPluginConfiguration()['auth_key']);
  }

  /**
   * Creates the HTTP price provider.
   *
   * @param array<string, mixed> $overrides
   *   Plugin configuration overrides.
   */
  protected function httpPriceProvider(array $overrides = []): PriceProvider {
    $provider = PriceProvider::create([
      'id' => 'erp_prices',
      'label' => 'ERP prices',
      'plugin' => 'http_json',
      'configuration' => $this->httpConfiguration($overrides),
    ]);
    $provider->save();
    return $provider;
  }

  /**
   * Returns an HTTP provider configuration.
   *
   * @param array<string, mixed> $overrides
   *   Overrides.
   *
   * @return array<string, mixed>
   *   The configuration.
   */
  protected function httpConfiguration(array $overrides = []): array {
    return $overrides + [
      'endpoint' => 'https://erp.example.test/prices',
      'auth_type' => 'bearer',
      'auth_key' => 'erp_token',
      'auth_header' => 'X-Api-Key',
      'connect_timeout' => 1.0,
      'timeout' => 2.5,
      'max_response_bytes' => 1048576,
      'batch_size' => 50,
      'allow_private_network' => FALSE,
      'allow_http' => FALSE,
    ];
  }

  /**
   * Returns a request the client sent.
   */
  protected function sent(int $index): RequestInterface {
    $entry = $this->history[$index] ?? NULL;
    $this->assertIsArray($entry);
    $request = $entry['request'] ?? NULL;
    $this->assertInstanceOf(RequestInterface::class, $request);
    return $request;
  }

  /**
   * Returns the options a request was sent with.
   *
   * @return array<string, mixed>
   *   The options.
   */
  protected function sentOptions(int $index): array {
    $entry = $this->history[$index] ?? NULL;
    $this->assertIsArray($entry);
    $options = $entry['options'] ?? NULL;
    $this->assertIsArray($options);
    return $options;
  }

  /**
   * Builds a JSON response.
   *
   * @param array<mixed> $data
   *   The data.
   */
  protected function json(array $data): Response {
    return new Response(200, ['Content-Type' => 'application/json; charset=utf-8'], json_encode($data, JSON_THROW_ON_ERROR));
  }

  /**
   * Runs a transaction lookup for the customer.
   */
  protected function transaction(ProductVariationInterface $variation): PriceLookup {
    return $this->container->get('commerce_live_data.price_manager')->lookup($variation, '1', $this->customer, $this->store, LookupPurpose::Transaction);
  }

}
