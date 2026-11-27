<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\remote_data_cache\Event\CircuitStateEvent;
use Drupal\remote_data_cache\Event\RemoteDataEvents;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * A circuit breaker per remote source, shared by every PHP worker.
 *
 * After a threshold of consecutive failures the circuit opens and calls are
 * skipped for the cooldown, so a struggling ERP stops costing each storefront
 * request a full timeout. When the cooldown ends, exactly one worker (held by
 * a lock) sends a probe call; success closes the circuit, failure re-opens it.
 *
 * State lives in the key-value store rather than the cache so that a cache
 * clear during an incident does not hammer a source that is still down.
 * Counting is read-modify-write without a transaction: under heavy
 * concurrency the count can lag by a few failures, which only delays the
 * opening slightly.
 */
final class CircuitBreaker {

  /**
   * The key-value collection holding breaker records.
   */
  public const string COLLECTION = 'remote_data_cache.circuit';

  /**
   * How long a probe may hold the probe lock, in seconds.
   */
  protected const int PROBE_LOCK_TIMEOUT = 30;

  /**
   * The key-value store.
   */
  protected KeyValueStoreInterface $store;

  /**
   * Probe locks held by this process, keyed by state key.
   *
   * @var array<string, true>
   */
  protected array $probes = [];

  /**
   * Constructs a new CircuitBreaker.
   */
  public function __construct(
    KeyValueFactoryInterface $key_value_factory,
    #[Autowire(service: 'lock')]
    protected LockBackendInterface $lock,
    protected TimeInterface $time,
    #[Autowire(service: 'logger.channel.remote_data_cache')]
    protected LoggerInterface $logger,
    protected EventDispatcherInterface $eventDispatcher,
  ) {
    $this->store = $key_value_factory->get(self::COLLECTION);
  }

  /**
   * Returns the stored breaker record for a source.
   *
   * @return array{state: \Drupal\remote_data_cache\CircuitState, failures: int, opened: int, changed: int}
   *   The record.
   *
   * @phpstan-impure
   */
  public function getRecord(RemoteSourceInterface $source): array {
    $record = $this->store->get($source->getSourceKey());
    $record = is_array($record) ? $record : [];
    return [
      'state' => CircuitState::tryFrom((string) ($record['state'] ?? '')) ?? CircuitState::Closed,
      'failures' => (int) ($record['failures'] ?? 0),
      'opened' => (int) ($record['opened'] ?? 0),
      'changed' => (int) ($record['changed'] ?? 0),
    ];
  }

  /**
   * Returns the seconds until an open circuit lets a probe through.
   *
   * @return int
   *   0 when the circuit is closed or a probe may run now.
   *
   * @phpstan-impure
   */
  public function getRetryAfter(RemoteSourceInterface $source): int {
    $record = $this->getRecord($source);
    if ($record['state'] !== CircuitState::Open) {
      return 0;
    }
    return max(0, $record['opened'] + $source->getCircuitCooldown() - $this->time->getCurrentTime());
  }

  /**
   * Decides whether a call to the source may go ahead.
   *
   * Side effect: when an open circuit's cooldown has ended, this claims the
   * probe and moves the circuit to half-open; the caller must then report
   * the outcome through recordSuccess() or recordFailure().
   */
  public function allowsCall(RemoteSourceInterface $source): bool {
    $key = $source->getSourceKey();
    if (isset($this->probes[$key])) {
      return TRUE;
    }
    $record = $this->getRecord($source);
    if ($record['state'] === CircuitState::Closed) {
      return TRUE;
    }
    // One read of the record serves both checks.
    if ($record['state'] === CircuitState::Open && $record['opened'] + $source->getCircuitCooldown() > $this->time->getCurrentTime()) {
      return FALSE;
    }
    // The cooldown is over (or a half-open probe was abandoned): only the
    // worker that wins the lock may probe.
    if (!$this->lock->acquire(self::probeLockName($key), self::PROBE_LOCK_TIMEOUT)) {
      return FALSE;
    }
    $this->probes[$key] = TRUE;
    if ($record['state'] !== CircuitState::HalfOpen) {
      $this->write($source, CircuitState::HalfOpen, $record['failures'], $record['opened']);
    }
    return TRUE;
  }

  /**
   * Records a successful call.
   */
  public function recordSuccess(RemoteSourceInterface $source): void {
    $record = $this->getRecord($source);
    if ($record['state'] !== CircuitState::Closed || $record['failures'] > 0) {
      $this->write($source, CircuitState::Closed, 0, 0);
      if ($record['state'] !== CircuitState::Closed) {
        $this->logger->notice('Remote source %source recovered; its circuit is closed again.', [
          '%source' => $source->getSourceLabel(),
        ]);
        $this->notify($source, $record['state'], CircuitState::Closed, 0);
      }
    }
    $this->releaseProbe($source);
  }

  /**
   * Records a failed call.
   */
  public function recordFailure(RemoteSourceInterface $source): void {
    $record = $this->getRecord($source);
    $failures = $record['failures'] + 1;
    $now = $this->time->getCurrentTime();
    if ($record['state'] !== CircuitState::Closed) {
      // A probe (or a straggler) failed: stay open for another cooldown.
      $this->write($source, CircuitState::Open, $failures, $now);
      $this->logger->warning('Remote source %source is still failing; calls stay skipped for @cooldown seconds.', [
        '%source' => $source->getSourceLabel(),
        '@cooldown' => $source->getCircuitCooldown(),
      ]);
      if ($record['state'] !== CircuitState::Open) {
        $this->notify($source, $record['state'], CircuitState::Open, $failures);
      }
    }
    elseif ($failures >= $source->getCircuitThreshold()) {
      $this->write($source, CircuitState::Open, $failures, $now);
      $this->logger->warning('Remote source %source failed @count times in a row; its circuit is open and calls are skipped for @cooldown seconds.', [
        '%source' => $source->getSourceLabel(),
        '@count' => $failures,
        '@cooldown' => $source->getCircuitCooldown(),
      ]);
      $this->notify($source, CircuitState::Closed, CircuitState::Open, $failures);
    }
    else {
      $this->write($source, CircuitState::Closed, $failures, 0);
    }
    $this->releaseProbe($source);
  }

  /**
   * Closes the circuit by hand, for example after fixing the source.
   */
  public function reset(RemoteSourceInterface $source): void {
    $record = $this->getRecord($source);
    $this->store->delete($source->getSourceKey());
    $this->releaseProbe($source);
    if ($record['state'] !== CircuitState::Closed) {
      $this->notify($source, $record['state'], CircuitState::Closed, 0);
    }
  }

  /**
   * Deletes the record for a source that no longer exists.
   */
  public function delete(string $state_key): void {
    $this->store->delete($state_key);
  }

  /**
   * Writes a breaker record.
   */
  protected function write(RemoteSourceInterface $source, CircuitState $state, int $failures, int $opened): void {
    $this->store->set($source->getSourceKey(), [
      'state' => $state->value,
      'failures' => $failures,
      'opened' => $opened,
      'changed' => $this->time->getCurrentTime(),
    ]);
  }

  /**
   * Releases the probe lock if this process holds it.
   */
  protected function releaseProbe(RemoteSourceInterface $source): void {
    $key = $source->getSourceKey();
    if (isset($this->probes[$key])) {
      unset($this->probes[$key]);
      $this->lock->release(self::probeLockName($key));
    }
  }

  /**
   * Returns the lock name guarding a source's probe.
   */
  public static function probeLockName(string $state_key): string {
    return 'remote_data_cache_probe:' . $state_key;
  }

  /**
   * Dispatches the state change event.
   */
  protected function notify(RemoteSourceInterface $source, CircuitState $previous, CircuitState $current, int $failures): void {
    $this->eventDispatcher->dispatch(new CircuitStateEvent($source, $previous, $current, $failures), RemoteDataEvents::CIRCUIT_STATE);
  }

}
