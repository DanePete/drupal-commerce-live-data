<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data_test\Plugin\Commerce\LivePriceProvider;

use Drupal\commerce_live_data\Attribute\LivePriceProvider;
use Drupal\commerce_live_data\Plugin\Commerce\LivePriceProvider\FakePriceProvider;
use Drupal\commerce_live_data\Provider\PriceResponse;
use Drupal\commerce_live_data_test\CallRecorder;
use Drupal\commerce_price\Price;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\remote_data_cache\Exception\RemoteCallException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A fake price provider that records every call.
 *
 * State can change its answers without a config save, the way an ERP's data
 * changes without Drupal knowing: 'commerce_live_data_test.price_override'
 * maps SKUs to amounts, and 'commerce_live_data_test.price_failure' makes
 * every call fail with a 503.
 */
#[LivePriceProvider(
  id: 'test_recording',
  label: new TranslatableMarkup('Recording fake (test)'),
)]
class RecordingPriceProvider extends FakePriceProvider implements ContainerFactoryPluginInterface {

  /**
   * Constructs a new RecordingPriceProvider.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state store.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    #[Autowire(service: 'state')]
    protected StateInterface $state,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public function fetchPrices(array $requests): array {
    CallRecorder::record('price', $requests);
    $state = $this->state;
    $state->resetCache();
    if ($state->get('commerce_live_data_test.price_failure')) {
      throw RemoteCallException::httpStatus(503);
    }
    $responses = parent::fetchPrices($requests);
    $overrides = $state->get('commerce_live_data_test.price_override', []);
    // A multi-currency ERP answers in the currency asked for, unless a test
    // makes it answer one SKU in another.
    $currencies = $state->get('commerce_live_data_test.currency_override', []);
    foreach ($requests as $key => $request) {
      $currency = $currencies[$request->sku] ?? ($state->get('commerce_live_data_test.answer_in_request_currency') ? $request->currencyCode : (string) $this->configuration['currency_code']);
      if (isset($overrides[$request->sku])) {
        $responses[$key] = PriceResponse::found(new Price((string) $overrides[$request->sku], $currency));
      }
      elseif (isset($responses[$key]) && $responses[$key]->price !== NULL && $currency !== $responses[$key]->price->getCurrencyCode()) {
        $responses[$key] = PriceResponse::found(new Price($responses[$key]->price->getNumber(), $currency));
      }
    }
    return $responses;
  }

}
