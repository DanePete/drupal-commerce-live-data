<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data_test\Plugin\Commerce\LivePriceProvider;

use Drupal\commerce_live_data\Attribute\LivePriceProvider;
use Drupal\commerce_live_data\Plugin\Commerce\LivePriceProvider\LivePriceProviderInterface;
use Drupal\commerce_live_data\Plugin\Commerce\LiveProviderPluginBase;
use Drupal\commerce_live_data_test\CallRecorder;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A price provider with a bug: it throws a TypeError on every call.
 *
 * Proves that a broken third-party plugin costs a lookup, not the page.
 */
#[LivePriceProvider(
  id: 'test_broken',
  label: new TranslatableMarkup('Broken (test)'),
)]
class BrokenPriceProvider extends LiveProviderPluginBase implements LivePriceProviderInterface {

  /**
   * {@inheritdoc}
   */
  public function fetchPrices(array $requests): array {
    CallRecorder::record('price', $requests);
    throw new \TypeError('A bug in a provider plugin.');
  }

}
