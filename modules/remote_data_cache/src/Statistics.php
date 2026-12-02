<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\DestructableInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Counts lookups, cache hits, calls, failures and latency per remote source.
 *
 * Counters are kept in memory during the request and written once, at the
 * end of the request, as one atomic increment per source and hour. A
 * request that never touched a source writes nothing.
 */
final class Statistics implements DestructableInterface {

  /**
   * The statistics table.
   */
  public const string TABLE = 'remote_data_cache_stats';

  /**
   * The counter columns.
   */
  public const array METRICS = [
    'lookups',
    'cache_hits',
    'not_found',
    'calls',
    'failures',
    'timeouts',
    'skipped',
    'stale',
    'fallbacks',
  ];

  /**
   * Latency histogram columns, keyed by their upper bound in milliseconds.
   *
   * Calls slower than the last bound go into "lat_slow".
   */
  public const array LATENCY_BUCKETS = [
    100 => 'lat_100',
    250 => 'lat_250',
    500 => 'lat_500',
    1000 => 'lat_1000',
    2500 => 'lat_2500',
  ];

  /**
   * Pending counters: state key => hour => column => value.
   *
   * @var array<string, array<int, array<string, int>>>
   */
  protected array $pending = [];

  /**
   * Whether a flush failure was already logged in this process.
   */
  protected bool $flushFailureLogged = FALSE;

  /**
   * Constructs a new Statistics service.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The clock.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger.
   * @param string $settingsName
   *   The config object whose 'statistics.enabled' switches counting on.
   */
  public function __construct(
    protected Connection $database,
    protected TimeInterface $time,
    protected ConfigFactoryInterface $configFactory,
    #[Autowire(service: 'logger.channel.remote_data_cache')]
    protected LoggerInterface $logger,
    protected string $settingsName,
  ) {}

  /**
   * Increments a counter.
   *
   * @param \Drupal\remote_data_cache\RemoteSourceInterface $source
   *   The source.
   * @param string $metric
   *   One of self::METRICS.
   * @param int $by
   *   The increment.
   */
  public function increment(RemoteSourceInterface $source, string $metric, int $by = 1): void {
    if ($by <= 0 || !in_array($metric, self::METRICS, TRUE) || !$this->isEnabled()) {
      return;
    }
    $row = &$this->row($source->getSourceKey());
    $row[$metric] = ($row[$metric] ?? 0) + $by;
  }

  /**
   * Records the latency of one call.
   */
  public function recordLatency(RemoteSourceInterface $source, int $milliseconds): void {
    if (!$this->isEnabled()) {
      return;
    }
    $milliseconds = max(0, $milliseconds);
    $row = &$this->row($source->getSourceKey());
    $row['latency_sum'] = ($row['latency_sum'] ?? 0) + $milliseconds;
    $row['latency_max'] = max($row['latency_max'] ?? 0, $milliseconds);
    $column = 'lat_slow';
    foreach (self::LATENCY_BUCKETS as $bound => $bucket_column) {
      if ($milliseconds < $bound) {
        $column = $bucket_column;
        break;
      }
    }
    $row[$column] = ($row[$column] ?? 0) + 1;
  }

  /**
   * {@inheritdoc}
   */
  public function destruct(): void {
    $this->flush();
  }

  /**
   * Writes pending counters.
   *
   * Statistics must never break a storefront request, so a database error is
   * logged once and the counters are dropped.
   */
  public function flush(): void {
    if ($this->pending === []) {
      return;
    }
    $pending = $this->pending;
    $this->pending = [];
    try {
      foreach ($pending as $source => $hours) {
        foreach ($hours as $hour => $counters) {
          $query = $this->database->merge(self::TABLE)
            ->insertFields($counters)
            ->keys(['source' => $source, 'bucket' => $hour]);
          foreach ($counters as $column => $value) {
            if ($column === 'latency_max') {
              $query->expression($column, 'CASE WHEN [latency_max] < :max_a THEN :max_b ELSE [latency_max] END', [
                ':max_a' => $value,
                ':max_b' => $value,
              ]);
            }
            else {
              // Placeholders must be unique across the whole UPDATE.
              $query->expression($column, '[' . $column . '] + :inc_' . $column, [':inc_' . $column => $value]);
            }
          }
          $query->execute();
        }
      }
    }
    catch (\Exception $e) {
      if (!$this->flushFailureLogged) {
        $this->flushFailureLogged = TRUE;
        $this->logger->error('Remote data statistics could not be written: @type.', ['@type' => get_class($e)]);
      }
    }
  }

  /**
   * Returns totals for a source since a time.
   *
   * @param string $state_key
   *   The source key.
   * @param int $since
   *   The Unix timestamp to count from (rounded down to the hour).
   *
   * @return array<string, int|float|null>
   *   The counters, plus "hit_rate" (0-1 or NULL), "latency_avg",
   *   "latency_p50" and "latency_p95" (milliseconds or NULL; the percentiles
   *   are the upper bound of the histogram bucket they fall in, never more
   *   than the slowest call).
   */
  public function getSummary(string $state_key, int $since): array {
    $columns = array_merge(self::METRICS, ['latency_sum'], array_values(self::LATENCY_BUCKETS), ['lat_slow']);
    $query = $this->database->select(self::TABLE, 's')
      ->condition('source', $state_key)
      ->condition('bucket', $this->hour($since), '>=');
    foreach ($columns as $column) {
      $query->addExpression('SUM([' . $column . '])', $column);
    }
    $query->addExpression('MAX([latency_max])', 'latency_max');
    $row = $query->execute()?->fetchAssoc() ?: [];
    $totals = [];
    foreach (array_merge($columns, ['latency_max']) as $column) {
      $totals[$column] = (int) ($row[$column] ?? 0);
    }

    $lookups = $totals['lookups'] ?? 0;
    $calls = $totals['calls'] ?? 0;
    $totals['hit_rate'] = $lookups > 0 ? round(($totals['cache_hits'] ?? 0) / $lookups, 4) : NULL;
    $totals['latency_avg'] = $calls > 0 ? (int) round(($totals['latency_sum'] ?? 0) / $calls) : NULL;
    $totals['latency_p50'] = $this->percentile($totals, 0.5);
    $totals['latency_p95'] = $this->percentile($totals, 0.95);
    return $totals;
  }

  /**
   * Deletes rows older than the given time.
   *
   * @return int
   *   The number of rows deleted.
   */
  public function purge(int $before): int {
    return (int) $this->database->delete(self::TABLE)
      ->condition('bucket', $this->hour($before), '<')
      ->execute();
  }

  /**
   * Deletes all rows for a source.
   */
  public function deleteSource(string $state_key): void {
    unset($this->pending[$state_key]);
    $this->database->delete(self::TABLE)->condition('source', $state_key)->execute();
  }

  /**
   * Deletes all rows of the sources whose key starts with a prefix.
   *
   * For a consumer module's uninstall: it removes its own sources and leaves
   * other consumers' counters alone.
   */
  public function deleteSourcesByPrefix(string $prefix): void {
    foreach (array_keys($this->pending) as $key) {
      if (str_starts_with((string) $key, $prefix)) {
        unset($this->pending[$key]);
      }
    }
    $this->database->delete(self::TABLE)
      ->condition('source', $this->database->escapeLike($prefix) . '%', 'LIKE')
      ->execute();
  }

  /**
   * Returns the histogram bucket bound a percentile falls in.
   *
   * @param array<string, int|float|null> $totals
   *   The totals, including the histogram columns.
   * @param float $fraction
   *   The percentile, as a fraction (0.95 for p95).
   *
   * @return int|null
   *   The bucket's upper bound in milliseconds, or the observed maximum when
   *   that is lower (and for the open-ended bucket), or NULL without data.
   */
  public function percentile(array $totals, float $fraction): ?int {
    $count = 0;
    foreach (self::LATENCY_BUCKETS as $column) {
      $count += (int) ($totals[$column] ?? 0);
    }
    $count += (int) ($totals['lat_slow'] ?? 0);
    if ($count === 0) {
      return NULL;
    }
    $target = (int) ceil($count * $fraction);
    $max = isset($totals['latency_max']) ? (int) $totals['latency_max'] : NULL;
    $seen = 0;
    foreach (self::LATENCY_BUCKETS as $bound => $column) {
      $seen += (int) ($totals[$column] ?? 0);
      if ($seen >= $target) {
        // A bucket's bound is only an upper bound: no call was slower than
        // the slowest one observed (0 when every call took under 1 ms).
        return $max === NULL ? $bound : min($bound, $max);
      }
    }
    return (int) $max;
  }

  /**
   * Returns a reference to the pending row for a source and this hour.
   *
   * @return array<string, int>
   *   The row, by reference.
   */
  protected function &row(string $state_key): array {
    $hour = $this->hour($this->time->getCurrentTime());
    if (!isset($this->pending[$state_key][$hour])) {
      $this->pending[$state_key][$hour] = [];
    }
    return $this->pending[$state_key][$hour];
  }

  /**
   * Rounds a timestamp down to the hour.
   */
  protected function hour(int $timestamp): int {
    return $timestamp - ($timestamp % 3600);
  }

  /**
   * Whether statistics are collected.
   */
  protected function isEnabled(): bool {
    return (bool) ($this->configFactory->get($this->settingsName)->get('statistics.enabled') ?? TRUE);
  }

}
