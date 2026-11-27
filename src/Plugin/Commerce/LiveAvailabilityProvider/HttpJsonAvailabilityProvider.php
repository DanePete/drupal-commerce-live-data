<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Plugin\Commerce\LiveAvailabilityProvider;

use Drupal\commerce_live_data\Attribute\LiveAvailabilityProvider;
use Drupal\commerce_live_data\Plugin\Commerce\HttpJsonProviderTrait;
use Drupal\commerce_live_data\Plugin\Commerce\LiveProviderPluginBase;
use Drupal\commerce_live_data\Provider\AvailabilityResponse;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\key\KeyRepositoryInterface;
use Drupal\remote_data_cache\Exception\RemoteCallException;
use Drupal\remote_data_cache\Http\JsonHttpClient;
use Drupal\remote_data_cache\Http\OutboundUrlGuard;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Fetches per-location availability from a JSON endpoint.
 *
 * The format is documented in the module README ("HTTP JSON contract").
 */
#[LiveAvailabilityProvider(
  id: 'http_json',
  label: new TranslatableMarkup('HTTP JSON endpoint'),
  description: new TranslatableMarkup('Posts the items to check to a JSON endpoint, authenticated with a key from the Key module.'),
)]
class HttpJsonAvailabilityProvider extends LiveProviderPluginBase implements LiveAvailabilityProviderInterface, ContainerFactoryPluginInterface {

  use HttpJsonProviderTrait;

  /**
   * The most locations accepted per item.
   */
  protected const int MAX_LOCATIONS = 500;

  /**
   * Constructs a new HttpJsonAvailabilityProvider.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\remote_data_cache\Http\JsonHttpClient $httpClient
   *   The JSON HTTP client.
   * @param \Drupal\remote_data_cache\Http\OutboundUrlGuard $urlGuard
   *   The SSRF guard.
   * @param \Drupal\key\KeyRepositoryInterface $keyRepository
   *   The key repository.
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   The event dispatcher.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    #[Autowire(service: 'remote_data_cache.http_client')]
    protected JsonHttpClient $httpClient,
    #[Autowire(service: 'remote_data_cache.url_guard')]
    protected OutboundUrlGuard $urlGuard,
    #[Autowire(service: 'key.repository')]
    protected KeyRepositoryInterface $keyRepository,
    #[Autowire(service: 'event_dispatcher')]
    protected EventDispatcherInterface $eventDispatcher,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return $this->httpDefaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    return $this->buildHttpConfigurationForm($form);
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $this->validateHttpConfigurationForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $this->submitHttpConfigurationForm($form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function fetchAvailability(array $requests): array {
    if ($requests === []) {
      return [];
    }
    $first = reset($requests);
    $items = [];
    $key_by_id = [];
    $index = 0;
    foreach ($requests as $key => $request) {
      $id = (string) ++$index;
      $key_by_id[$id] = $key;
      $items[] = ['id' => $id, 'sku' => $request->sku];
    }
    $data = $this->sendJson(ProviderKind::Availability, [
      'type' => 'availability',
      'customer' => $first->customerKey,
      'store' => $first->storeUuid,
      'items' => $items,
    ]);

    $responses = [];
    foreach ($this->responseItems($data) as $item) {
      $id = (string) $item['id'];
      if (!isset($key_by_id[$id]) || isset($responses[$key_by_id[$id]])) {
        continue;
      }
      $responses[$key_by_id[$id]] = $this->parseItem($item);
    }
    if (count($responses) < count($requests)) {
      throw RemoteCallException::invalidResponse(sprintf('The response answered %d of %d items.', count($responses), count($requests)));
    }
    return $responses;
  }

  /**
   * Parses one response item.
   *
   * @param array<string, mixed> $item
   *   The item.
   *
   * @throws \Drupal\remote_data_cache\Exception\RemoteCallException
   *   When the item breaks the contract.
   */
  protected function parseItem(array $item): AvailabilityResponse {
    $found = $item['found'] ?? TRUE;
    $backorderable = $item['backorderable'] ?? FALSE;
    if (!is_bool($found) || !is_bool($backorderable)) {
      throw RemoteCallException::invalidResponse('A response item has a non-boolean "found" or "backorderable".');
    }
    if (!$found) {
      return AvailabilityResponse::notFound();
    }
    if (!array_key_exists('locations', $item)) {
      // A found item must say where; reading a missing list as "nowhere"
      // would make every item look sold out.
      throw RemoteCallException::invalidResponse('A found response item has no "locations" list.');
    }
    $locations = $item['locations'];
    if (!is_array($locations) || !array_is_list($locations) || count($locations) > self::MAX_LOCATIONS) {
      throw RemoteCallException::invalidResponse(sprintf('A response item has a "locations" value that is not a list of at most %d entries.', self::MAX_LOCATIONS));
    }
    $quantities = [];
    foreach ($locations as $location) {
      if (!is_array($location) || !isset($location['code'], $location['available'])
        || !is_scalar($location['code']) || !(is_string($location['available']) || is_int($location['available']) || is_float($location['available']))) {
        throw RemoteCallException::invalidResponse('A location entry needs a "code" and an "available" quantity.');
      }
      $code = (string) $location['code'];
      if (!isset($quantities[$code])) {
        $quantities[$code] = $location['available'];
      }
    }
    try {
      return new AvailabilityResponse(TRUE, $quantities, $backorderable);
    }
    catch (\InvalidArgumentException $e) {
      throw RemoteCallException::invalidResponse('A location entry has an invalid code or quantity.', $e);
    }
  }

}
