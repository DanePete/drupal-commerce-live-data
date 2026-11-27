<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data;

use Drupal\remote_data_cache\RemoteSourceInterface;

/**
 * A remote source with no Commerce behind it, for the component's tests.
 */
final class TestSource implements RemoteSourceInterface {

  /**
   * Constructs a new TestSource.
   */
  public function __construct(
    protected string $key = 'test:catalog',
    protected string $label = 'Test catalog',
    protected int $threshold = 3,
    protected int $cooldown = 60,
    protected int $slowMs = 0,
    protected int $budgetMs = 5000,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getSourceKey(): string {
    return $this->key;
  }

  /**
   * {@inheritdoc}
   */
  public function getSourceLabel(): string {
    return $this->label;
  }

  /**
   * {@inheritdoc}
   */
  public function getCircuitThreshold(): int {
    return $this->threshold;
  }

  /**
   * {@inheritdoc}
   */
  public function getCircuitCooldown(): int {
    return $this->cooldown;
  }

  /**
   * {@inheritdoc}
   */
  public function getSlowCallThreshold(): int {
    return $this->slowMs;
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestBudget(): int {
    return $this->budgetMs;
  }

}
