<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\remote_data_cache\Exception\RemoteCallException;
use Drupal\remote_data_cache\Exception\RemoteCallSkippedException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs every remote call under the same safety rules.
 *
 * In order: a source that failed earlier in this process is skipped for its
 * cooldown (so one page never waits for the same dead system twice); an open
 * circuit is skipped; the call is timed; anything it throws, including a bug
 * in third-party code, becomes a RemoteCallException; the outcome feeds the
 * breaker, the health record and the statistics.
 */
final class RemoteCallInvoker {

  /**
   * When each source last failed in this process, keyed by source key.
   *
   * @var array<string, int>
   */
  protected array $failedAt = [];

  /**
   * Constructs a new RemoteCallInvoker.
   */
  public function __construct(
    protected CircuitBreaker $circuitBreaker,
    protected HealthStore $health,
    protected Statistics $statistics,
    protected TimeInterface $time,
    #[Autowire(service: 'logger.channel.remote_data_cache')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * Calls a remote source.
   *
   * @param \Drupal\remote_data_cache\RemoteSourceInterface $source
   *   The source.
   * @param callable(): T $call
   *   The call.
   * @param bool $bypass_circuit
   *   TRUE to ignore the breaker and the per-process skip (administrator
   *   test lookups only).
   *
   * @return T
   *   What the call returned.
   *
   * @throws \Drupal\remote_data_cache\Exception\RemoteCallSkippedException
   *   When the call was skipped.
   * @throws \Drupal\remote_data_cache\Exception\RemoteCallException
   *   When the call failed.
   *
   * @template T
   */
  public function invoke(RemoteSourceInterface $source, callable $call, bool $bypass_circuit = FALSE): mixed {
    $key = $source->getSourceKey();
    if (!$bypass_circuit) {
      $failed_at = $this->failedAt[$key] ?? NULL;
      if ($failed_at !== NULL && $this->time->getCurrentTime() - $failed_at < $source->getCircuitCooldown()) {
        $this->statistics->increment($source, 'skipped');
        throw new RemoteCallSkippedException(FailureReason::ShortCircuit);
      }
      if (!$this->circuitBreaker->allowsCall($source)) {
        $this->statistics->increment($source, 'skipped');
        throw new RemoteCallSkippedException(FailureReason::CircuitOpen);
      }
    }

    $started = (int) hrtime(TRUE);
    try {
      $result = $call();
    }
    catch (RemoteCallException $e) {
      $this->fail($source, $e, $this->elapsed($started), $bypass_circuit);
      throw $e;
    }
    catch (\Throwable $e) {
      // A bug in a plugin must cost one lookup, never the page.
      $this->logger->error('Remote source %source threw @type at @file:@line.', [
        '%source' => $source->getSourceLabel(),
        '@type' => get_class($e),
        '@file' => basename($e->getFile()),
        '@line' => $e->getLine(),
      ]);
      $wrapped = new RemoteCallException(FailureReason::Error, sprintf('The remote call threw %s.', get_class($e)), NULL, $e);
      $this->fail($source, $wrapped, $this->elapsed($started), $bypass_circuit);
      throw $wrapped;
    }

    $elapsed = $this->elapsed($started);
    $this->statistics->increment($source, 'calls');
    $this->statistics->recordLatency($source, $elapsed);
    $slow = $source->getSlowCallThreshold();
    if ($slow > 0 && $elapsed > $slow) {
      // The answer is used, but a source this slow holds workers like one
      // that times out, so the breaker counts it.
      $this->health->recordFailure($source, FailureReason::Slow, sprintf('Answered in %d ms, over the %d ms threshold.', $elapsed, $slow), $elapsed);
      if (!$bypass_circuit) {
        $this->circuitBreaker->recordFailure($source);
      }
      return $result;
    }
    $this->health->recordSuccess($source, $elapsed);
    unset($this->failedAt[$key]);
    if (!$bypass_circuit) {
      $this->circuitBreaker->recordSuccess($source);
    }
    return $result;
  }

  /**
   * Forgets per-process failures, for example after a circuit reset.
   */
  public function reset(): void {
    $this->failedAt = [];
  }

  /**
   * Records a failed call.
   */
  protected function fail(RemoteSourceInterface $source, RemoteCallException $e, int $elapsed, bool $bypass_circuit): void {
    $this->statistics->increment($source, 'calls');
    $this->statistics->increment($source, 'failures');
    if ($e->reason === FailureReason::Timeout) {
      $this->statistics->increment($source, 'timeouts');
    }
    $this->statistics->recordLatency($source, $elapsed);
    $this->health->recordFailure($source, $e->reason, $e->getMessage(), $elapsed);
    if (!$bypass_circuit) {
      $this->failedAt[$source->getSourceKey()] = $this->time->getCurrentTime();
      $this->circuitBreaker->recordFailure($source);
    }
  }

  /**
   * Returns the milliseconds since a hrtime() start.
   */
  protected function elapsed(int $started): int {
    return (int) round(((int) hrtime(TRUE) - $started) / 1_000_000);
  }

}
