<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce\Context;
use Drupal\commerce_live_data\Lookup\PriceLookup;
use Drupal\commerce_live_data\LookupPurpose;
use Drupal\commerce_live_data\LookupStatus;
use Drupal\commerce_live_data_test\CallRecorder;
use Drupal\commerce_live_data_test\EventSubscriber\EventRecorder;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Core\Session\AccountInterface;
use Drupal\remote_data_cache\CircuitBreaker;
use Drupal\remote_data_cache\CircuitState;
use Drupal\remote_data_cache\FailureReason;
use Drupal\remote_data_cache\RemoteCallInvoker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Tests the circuit breaker and the per-process skip.
 */
#[CoversClass(CircuitBreaker::class)]
#[CoversClass(RemoteCallInvoker::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class CircuitBreakerTest extends LiveDataKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * Kernel tests swap in a lock backend that grants every lock; the probe
   * test needs the real one.
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('lock', DatabaseLockBackend::class)->addArgument(new Reference('database'));
  }

  /**
   * Tests opening after N failures, skipping for M seconds, probe and close.
   */
  public function testOpensSkipsProbesAndCloses(): void {
    $customer = $this->createCustomer('olga');
    $variation = $this->createVariation('BR-1', '10.00');
    $provider = $this->createPriceProvider([['BR-1', '8.00']], ['circuit' => ['threshold' => 3, 'cooldown' => 60]]);
    $breaker = $this->container->get('remote_data_cache.circuit_breaker');
    \Drupal::state()->set('commerce_live_data_test.price_failure', TRUE);

    // Each failure in a new request (the per-process skip would otherwise
    // stop the second call). Two failures: still closed.
    foreach ([1, 2] as $failures) {
      $this->newRequest();
      $lookup = $this->transaction($variation, $customer);
      $this->assertSame(LookupStatus::Failed, $lookup->status);
      $this->assertSame(CircuitState::Closed, $breaker->getRecord($provider)['state']);
      $this->assertSame($failures, $breaker->getRecord($provider)['failures']);
    }
    // The third opens the circuit.
    $this->newRequest();
    $this->transaction($variation, $customer);
    $this->assertSame(CircuitState::Open, $breaker->getRecord($provider)['state']);
    $this->assertSame(60, $breaker->getRetryAfter($provider));
    $this->assertCount(3, CallRecorder::calls('price'));

    // While open, lookups are skipped without calling the provider.
    $this->advanceTime(59);
    $this->newRequest();
    $lookup = $this->transaction($variation, $customer);
    $this->assertSame(LookupStatus::Skipped, $lookup->status);
    $this->assertSame(FailureReason::CircuitOpen, $lookup->reason);
    $this->assertCount(3, CallRecorder::calls('price'));
    // The customer is still priced: the catalog price.
    $this->newRequest();
    $price = $this->container->get('commerce_price.chain_price_resolver')->resolve($variation, '1', new Context($customer, $this->store));
    $this->assertEquals(new Price('10.00', 'USD'), $price);

    // After the cooldown one probe goes through; it fails, so it re-opens.
    $this->advanceTime(2);
    $this->newRequest();
    $lookup = $this->transaction($variation, $customer);
    $this->assertSame(LookupStatus::Failed, $lookup->status);
    $this->assertCount(4, CallRecorder::calls('price'));
    $this->assertSame(CircuitState::Open, $breaker->getRecord($provider)['state']);
    $this->assertSame(60, $breaker->getRetryAfter($provider));

    // The provider recovers; the next probe closes the circuit.
    \Drupal::state()->set('commerce_live_data_test.price_failure', FALSE);
    $this->advanceTime(61);
    $this->newRequest();
    $lookup = $this->transaction($variation, $customer);
    $this->assertSame(LookupStatus::Found, $lookup->status);
    $this->assertEquals(new Price('8.00', 'USD'), $lookup->price);
    $record = $breaker->getRecord($provider);
    $this->assertSame(CircuitState::Closed, $record['state']);
    $this->assertSame(0, $record['failures']);

    $transitions = [];
    foreach ((array) \Drupal::state()->get(EventRecorder::KEY, []) as $event) {
      if (is_array($event) && $event['event'] === 'circuit') {
        $transitions[] = $event['from'] . '>' . $event['to'];
      }
    }
    $this->assertSame(['closed>open', 'half_open>open', 'half_open>closed'], $transitions);
  }

  /**
   * Tests that only one worker probes a circuit whose cooldown ended.
   */
  public function testOnlyOneProbe(): void {
    $provider = $this->createPriceProvider([], ['circuit' => ['threshold' => 1, 'cooldown' => 10]]);
    $breaker = $this->container->get('remote_data_cache.circuit_breaker');
    $breaker->recordFailure($provider);
    $this->assertFalse($breaker->allowsCall($provider));
    $this->advanceTime(11);

    // Another worker (another lock owner) already holds the probe lock.
    $lock = new DatabaseLockBackend($this->container->get('database'));
    $this->assertTrue($lock->acquire(CircuitBreaker::probeLockName($provider->getSourceKey()), 30));
    $this->assertFalse($breaker->allowsCall($provider), 'A second worker must not probe.');
    $lock->release(CircuitBreaker::probeLockName($provider->getSourceKey()));

    $this->assertTrue($breaker->allowsCall($provider));
    $this->assertSame(CircuitState::HalfOpen, $breaker->getRecord($provider)['state']);
    $breaker->recordSuccess($provider);
    $this->assertSame(CircuitState::Closed, $breaker->getRecord($provider)['state']);
  }

  /**
   * Tests that a request never waits for the same failing provider twice.
   */
  public function testFailureSkipsTheRestOfTheRequest(): void {
    $customer = $this->createCustomer('pia');
    $first = $this->createVariation('BR-2', '10.00');
    $second = $this->createVariation('BR-3', '10.00');
    $this->createPriceProvider([['BR-2', '1.00'], ['BR-3', '2.00']]);
    \Drupal::state()->set('commerce_live_data_test.price_failure', TRUE);

    $this->assertSame(LookupStatus::Failed, $this->transaction($first, $customer)->status);
    $skipped = $this->transaction($second, $customer);
    $this->assertSame(LookupStatus::Skipped, $skipped->status);
    $this->assertSame(FailureReason::ShortCircuit, $skipped->reason);
    $this->assertCount(1, CallRecorder::calls('price'));
  }

  /**
   * Tests that a buggy plugin is contained and counted like an outage.
   */
  public function testBrokenPluginIsContained(): void {
    $customer = $this->createCustomer('quin');
    $variation = $this->createVariation('BR-4', '12.00');
    $provider = $this->createPriceProvider([], [], 'test_broken');
    $price = $this->container->get('commerce_price.chain_price_resolver')->resolve($variation, '1', new Context($customer, $this->store));
    $this->assertEquals(new Price('12.00', 'USD'), $price);
    $this->assertSame(1, $this->container->get('remote_data_cache.circuit_breaker')->getRecord($provider)['failures']);
    $health = $this->container->get('remote_data_cache.health')->get($provider->getSourceKey());
    $this->assertSame('error', $health['last_reason']);
    $this->assertSame('The remote call threw TypeError.', $health['last_detail']);
  }

  /**
   * Tests the manual reset.
   */
  public function testReset(): void {
    $provider = $this->createPriceProvider([], ['circuit' => ['threshold' => 1, 'cooldown' => 600]]);
    $breaker = $this->container->get('remote_data_cache.circuit_breaker');
    $breaker->recordFailure($provider);
    $this->assertSame(CircuitState::Open, $breaker->getRecord($provider)['state']);
    $breaker->reset($provider);
    $this->assertSame(CircuitState::Closed, $breaker->getRecord($provider)['state']);
    $this->assertTrue($breaker->allowsCall($provider));
  }

  /**
   * Runs a transaction lookup.
   */
  protected function transaction(ProductVariationInterface $variation, AccountInterface $customer): PriceLookup {
    return $this->container->get('commerce_live_data.price_manager')->lookup($variation, '1', $customer, $this->store, LookupPurpose::Transaction);
  }

}
