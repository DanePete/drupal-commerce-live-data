<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce_live_data\Entity\PriceProvider;
use Drupal\commerce_live_data\LookupPurpose;
use Drupal\commerce_live_data\LookupStatus;
use Drupal\commerce_price\Price;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\key\Entity\Key;
use Drupal\remote_data_cache\FailureReason;
use Drupal\remote_data_cache\Http\JsonHttpClient;
use Drupal\Tests\commerce_live_data\StaticHostResolver;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the HTTP provider over real sockets on the loopback interface.
 *
 * Proves what mocks cannot: that the timeout really bounds the wall-clock
 * time a page waits, that curl aborts an oversized response mid-transfer,
 * and that the pinned address is honored. Nothing leaves the machine.
 */
#[CoversClass(JsonHttpClient::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class HttpJsonLiveServerTest extends LiveDataKernelTestBase {

  /**
   * The built-in web server process, when started.
   *
   * @var resource|null
   */
  protected $server = NULL;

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
    // A made-up name that no DNS knows; only the pinned address reaches it.
    StaticHostResolver::$hosts = ['erp.example.test' => ['127.0.0.1']];
    if (!extension_loaded('curl')) {
      $this->markTestSkipped('The curl extension is required.');
    }
    Key::create([
      'id' => 'live_token',
      'label' => 'Live token',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => 'token-live'],
      'key_input' => 'text_field',
    ])->save();
    $this->customer = $this->createCustomer('wes');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (is_resource($this->server)) {
      proc_terminate($this->server);
      proc_close($this->server);
    }
    parent::tearDown();
  }

  /**
   * Tests that a server that never answers costs at most the timeout.
   */
  public function testTimeoutBoundsWallClockTime(): void {
    // A listening socket that is never accepted: the kernel completes the
    // connection, the request is sent, and no answer ever comes.
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    $this->assertIsResource($socket, (string) $error);
    $port = (int) substr(strrchr((string) stream_socket_get_name($socket, FALSE), ':') ?: ':0', 1);
    $this->createHttpProvider('http://127.0.0.1:' . $port . '/prices', 1.0);
    $variation = $this->createVariation('LV-1', '10.00');

    $started = microtime(TRUE);
    $lookup = $this->container->get('commerce_live_data.price_manager')->lookup($variation, '1', $this->customer, $this->store, LookupPurpose::Transaction);
    $elapsed = microtime(TRUE) - $started;
    fclose($socket);

    $this->assertSame(LookupStatus::Failed, $lookup->status);
    $this->assertSame(FailureReason::Timeout, $lookup->reason);
    $this->assertGreaterThanOrEqual(0.9, $elapsed, 'The call waited for the timeout.');
    $this->assertLessThan(2.5, $elapsed, 'The call did not wait longer than the timeout.');
    $provider = PriceProvider::load('erp_prices');
    $this->assertNotNull($provider);
    $this->assertSame(1, $this->container->get('remote_data_cache.circuit_breaker')->getRecord($provider)['failures']);
  }

  /**
   * Tests prices, the size limit and redirects against a real server.
   */
  public function testRealServer(): void {
    $port = $this->startServer();
    $variation = $this->createVariation('LV-2', '10.00');
    $prices = $this->container->get('commerce_live_data.price_manager');

    $provider = $this->createHttpProvider('http://127.0.0.1:' . $port . '/prices', 2.0);
    $this->assertEquals(new Price('12.34', 'USD'), $prices->lookup($variation, '1', $this->customer, $this->store, LookupPurpose::Transaction)->price);

    // A host name is connected to through the address the guard checked
    // (CURLOPT_RESOLVE): erp.example.test exists in no DNS, yet it answers.
    $provider->delete();
    $this->newRequest();
    $provider = $this->createHttpProvider('http://erp.example.test:' . $port . '/prices', 2.0);
    $this->assertEquals(new Price('12.34', 'USD'), $prices->lookup($variation, '1', $this->customer, $this->store, LookupPurpose::Transaction)->price);

    // Two megabytes against a one megabyte limit: aborted, not buffered.
    $provider->delete();
    $this->newRequest();
    $this->createHttpProvider('http://127.0.0.1:' . $port . '/huge', 2.0);
    $lookup = $prices->lookup($variation, '1', $this->customer, $this->store, LookupPurpose::Transaction);
    $this->assertSame(FailureReason::InvalidResponse, $lookup->reason);
    $health = $this->container->get('remote_data_cache.health')->get('price:erp_prices');
    $this->assertSame('The response was larger than 1048576 bytes.', $health['last_detail']);

    // A redirect is a failure, never followed.
    PriceProvider::load('erp_prices')?->delete();
    $this->newRequest();
    $this->createHttpProvider('http://127.0.0.1:' . $port . '/redirect', 2.0);
    $lookup = $prices->lookup($variation, '1', $this->customer, $this->store, LookupPurpose::Transaction);
    $this->assertSame(FailureReason::HttpStatus, $lookup->reason);
  }

  /**
   * Creates the HTTP price provider for a loopback endpoint.
   */
  protected function createHttpProvider(string $endpoint, float $timeout): PriceProvider {
    $provider = PriceProvider::create([
      'id' => 'erp_prices',
      'label' => 'ERP prices',
      'plugin' => 'http_json',
      'configuration' => [
        'endpoint' => $endpoint,
        'auth_type' => 'bearer',
        'auth_key' => 'live_token',
        'auth_header' => 'X-Api-Key',
        'connect_timeout' => 0.5,
        'timeout' => $timeout,
        'max_response_bytes' => 1048576,
        'batch_size' => 50,
        // Loopback and http are refused unless allowed explicitly.
        'allow_private_network' => TRUE,
        'allow_http' => TRUE,
      ],
    ]);
    $provider->save();
    return $provider;
  }

  /**
   * Starts the fake ERP on a free loopback port and waits until it listens.
   *
   * @return int
   *   The port.
   */
  protected function startServer(): int {
    if (!function_exists('proc_open')) {
      $this->markTestSkipped('proc_open() is required to start a local test server.');
    }
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $this->assertIsResource($probe);
    $port = (int) substr(strrchr((string) stream_socket_get_name($probe, FALSE), ':') ?: ':0', 1);
    fclose($probe);
    $router = dirname(__DIR__, 2) . '/fixtures/fake-erp.php';
    $command = [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router];
    $process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $this->assertIsResource($process);
    $this->server = $process;

    // Wait for the condition (the port accepting connections), bounded.
    $deadline = microtime(TRUE) + 10;
    while (microtime(TRUE) < $deadline) {
      $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
      if ($connection !== FALSE) {
        fclose($connection);
        return $port;
      }
      usleep(20000);
    }
    $this->fail('The local test server did not start.');
  }

}
