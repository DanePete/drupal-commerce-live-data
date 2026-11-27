<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;

/**
 * Remembers each source's last success, last failure and recent failures.
 *
 * An ERP's speed is otherwise invisible once the site log has rolled over.
 * Entries describe failures only by reason code and a log-safe detail; no
 * customer data is stored.
 */
final class HealthStore {

  /**
   * The key-value collection holding health records.
   */
  public const string COLLECTION = 'remote_data_cache.health';

  /**
   * How many recent failures are kept per source.
   */
  public const int RECENT_LIMIT = 20;

  /**
   * How often a success is written, in seconds.
   *
   * A busy source succeeds many times a second; one write a minute keeps
   * "last success" accurate enough without a database write per call.
   */
  protected const int SUCCESS_WRITE_INTERVAL = 60;

  /**
   * The key-value store.
   */
  protected KeyValueStoreInterface $store;

  /**
   * Constructs a new HealthStore.
   */
  public function __construct(
    KeyValueFactoryInterface $key_value_factory,
    protected TimeInterface $time,
  ) {
    $this->store = $key_value_factory->get(self::COLLECTION);
  }

  /**
   * Returns the health record for a source.
   *
   * @return array{last_success: int|null, last_success_latency_ms: int|null, last_failure: int|null, last_reason: string|null, last_detail: string|null, recent: list<array{time: int, reason: string, detail: string, latency_ms: int}>}
   *   The record.
   */
  public function get(string $state_key): array {
    $record = $this->store->get($state_key);
    $record = is_array($record) ? $record : [];
    return [
      'last_success' => isset($record['last_success']) ? (int) $record['last_success'] : NULL,
      'last_success_latency_ms' => isset($record['last_success_latency_ms']) ? (int) $record['last_success_latency_ms'] : NULL,
      'last_failure' => isset($record['last_failure']) ? (int) $record['last_failure'] : NULL,
      'last_reason' => isset($record['last_reason']) ? (string) $record['last_reason'] : NULL,
      'last_detail' => isset($record['last_detail']) ? (string) $record['last_detail'] : NULL,
      'recent' => array_values(array_filter($record['recent'] ?? [], 'is_array')),
    ];
  }

  /**
   * Records a successful call.
   */
  public function recordSuccess(RemoteSourceInterface $source, int $latency_ms): void {
    $key = $source->getSourceKey();
    $record = $this->get($key);
    $now = $this->time->getCurrentTime();
    if ($record['last_success'] !== NULL && $now - $record['last_success'] < self::SUCCESS_WRITE_INTERVAL) {
      return;
    }
    $record['last_success'] = $now;
    $record['last_success_latency_ms'] = $latency_ms;
    $this->store->set($key, $record);
  }

  /**
   * Records a failed call.
   *
   * @param \Drupal\remote_data_cache\RemoteSourceInterface $source
   *   The source.
   * @param \Drupal\remote_data_cache\FailureReason $reason
   *   The failure category.
   * @param string $detail
   *   A log-safe description, truncated to 255 characters.
   * @param int $latency_ms
   *   How long the failed call took.
   */
  public function recordFailure(RemoteSourceInterface $source, FailureReason $reason, string $detail, int $latency_ms): void {
    $key = $source->getSourceKey();
    $record = $this->get($key);
    $now = $this->time->getCurrentTime();
    $detail = mb_substr($detail, 0, 255);
    $record['last_failure'] = $now;
    $record['last_reason'] = $reason->value;
    $record['last_detail'] = $detail;
    array_unshift($record['recent'], [
      'time' => $now,
      'reason' => $reason->value,
      'detail' => $detail,
      'latency_ms' => $latency_ms,
    ]);
    $record['recent'] = array_slice($record['recent'], 0, self::RECENT_LIMIT);
    $this->store->set($key, $record);
  }

  /**
   * Deletes the record for a source.
   */
  public function delete(string $state_key): void {
    $this->store->delete($state_key);
  }

}
