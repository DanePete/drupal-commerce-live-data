<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data_test\Plugin\Commerce\LiveAvailabilityProvider;

use Drupal\commerce_live_data\Attribute\LiveAvailabilityProvider;
use Drupal\commerce_live_data\Plugin\Commerce\LiveAvailabilityProvider\FakeAvailabilityProvider;
use Drupal\commerce_live_data\Provider\AvailabilityResponse;
use Drupal\commerce_live_data_test\CallRecorder;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\remote_data_cache\Exception\RemoteCallException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A fake availability provider that records every call.
 *
 * 'commerce_live_data_test.stock_override' maps SKUs to quantities per
 * location code; 'commerce_live_data_test.stock_failure' makes calls fail.
 */
#[LiveAvailabilityProvider(
  id: 'test_recording',
  label: new TranslatableMarkup('Recording fake (test)'),
)]
class RecordingAvailabilityProvider extends FakeAvailabilityProvider implements ContainerFactoryPluginInterface {

  /**
   * Constructs a new RecordingAvailabilityProvider.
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
  public function fetchAvailability(array $requests): array {
    CallRecorder::record('availability', $requests);
    $state = $this->state;
    $state->resetCache();
    if ($state->get('commerce_live_data_test.stock_failure')) {
      throw RemoteCallException::timeout('Simulated timeout.');
    }
    $responses = parent::fetchAvailability($requests);
    $overrides = $state->get('commerce_live_data_test.stock_override', []);
    foreach ($requests as $key => $request) {
      if (isset($overrides[$request->sku])) {
        $responses[$key] = new AvailabilityResponse(TRUE, $overrides[$request->sku]);
      }
    }
    return $responses;
  }

}
