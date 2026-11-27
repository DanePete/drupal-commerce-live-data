<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Functional;

use Drupal\commerce_live_data_test\CallRecorder;
use Drupal\Core\Url;
use Drupal\Tests\commerce\Functional\CommerceBrowserTestBase;
use Drupal\Tests\commerce_live_data\Traits\LiveDataSetupTrait;

/**
 * Shared setup for Commerce Live Data functional tests.
 */
abstract class LiveDataBrowserTestBase extends CommerceBrowserTestBase {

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
    'page_cache',
    'dynamic_page_cache',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->placeLiveFormatters();
    CallRecorder::reset();
  }

  /**
   * Returns the fragment endpoint URL for some tokens.
   *
   * @param string[] $tokens
   *   The fragment tokens.
   * @param array<string, string> $extra
   *   Extra query parameters.
   */
  protected function fragmentUrl(array $tokens, array $extra = []): Url {
    return Url::fromRoute('commerce_live_data.fragments', [], ['query' => ['items' => implode(',', $tokens)] + $extra]);
  }

  /**
   * Returns the recorded provider calls, read fresh from the test site.
   *
   * @return list<array{kind: string, skus: list<string>, quantities: list<string>, customer: string|null}>
   *   The calls.
   */
  protected function providerCalls(string $kind): array {
    $this->container->get('state')->resetCache();
    return CallRecorder::calls($kind);
  }

}
