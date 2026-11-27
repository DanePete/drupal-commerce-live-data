<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Plugin\Commerce\LivePriceProvider;

use Drupal\commerce_live_data\Attribute\LivePriceProvider;
use Drupal\commerce_live_data\Plugin\Commerce\HttpJsonProviderTrait;
use Drupal\commerce_live_data\Plugin\Commerce\LiveProviderPluginBase;
use Drupal\commerce_live_data\Provider\PriceResponse;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_price\Price;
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
 * Prices items through a JSON endpoint, the reference HTTP provider.
 *
 * The request and response format is documented in the module README
 * ("HTTP JSON contract"). To adapt it to an ERP's own format without a new
 * plugin, subscribe to LiveDataEvents::HTTP_REQUEST and HTTP_RESPONSE.
 */
#[LivePriceProvider(
  id: 'http_json',
  label: new TranslatableMarkup('HTTP JSON endpoint'),
  description: new TranslatableMarkup('Posts the items to price to a JSON endpoint, authenticated with a key from the Key module.'),
)]
class HttpJsonPriceProvider extends LiveProviderPluginBase implements LivePriceProviderInterface, ContainerFactoryPluginInterface {

  use HttpJsonProviderTrait;

  /**
   * Constructs a new HttpJsonPriceProvider.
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
  public function fetchPrices(array $requests): array {
    if ($requests === []) {
      return [];
    }
    $first = reset($requests);
    $items = [];
    $key_by_id = [];
    $index = 0;
    foreach ($requests as $key => $request) {
      // Short positional IDs keep the payload small and free of cache keys.
      $id = (string) ++$index;
      $key_by_id[$id] = $key;
      $items[] = ['id' => $id, 'sku' => $request->sku, 'quantity' => $request->quantity];
    }
    $data = $this->sendJson(ProviderKind::Price, [
      'type' => 'price',
      'customer' => $first->customerKey,
      'store' => $first->storeUuid,
      'currency' => $first->currencyCode,
      'items' => $items,
    ]);

    $responses = [];
    foreach ($this->responseItems($data) as $item) {
      $id = (string) $item['id'];
      if (!isset($key_by_id[$id]) || isset($responses[$key_by_id[$id]])) {
        // Unknown and repeated IDs are ignored; the first answer counts.
        continue;
      }
      $responses[$key_by_id[$id]] = $this->parseItem($item);
    }
    if (count($responses) < count($requests)) {
      // A missing item is not "no price": the contract says so with
      // "found": false. Anything else is an ERP or mapping fault.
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
   *   When the item breaks the contract. One malformed price fails the whole
   *   call: an ERP sending bad data must be noticed, not quietly treated as
   *   "no price". Only "found": false means no price; an item without a
   *   usable amount (missing, null, renamed) is malformed.
   */
  protected function parseItem(array $item): PriceResponse {
    $found = $item['found'] ?? TRUE;
    if (!is_bool($found)) {
      throw RemoteCallException::invalidResponse('A response item has a non-boolean "found".');
    }
    if (!$found) {
      return PriceResponse::notFound();
    }
    if (!array_key_exists('amount', $item) || $item['amount'] === NULL) {
      throw RemoteCallException::invalidResponse('A found response item has no "amount".');
    }
    $amount = $item['amount'];
    if (is_int($amount)) {
      $amount = (string) $amount;
    }
    elseif (is_float($amount) && is_finite($amount)) {
      $amount = rtrim(rtrim(sprintf('%.6F', $amount), '0'), '.');
    }
    if (is_string($amount) && str_starts_with($amount, '-')) {
      // No ERP means to charge less than nothing: a data fault, which fails
      // the call so the breaker and the status page see it.
      throw RemoteCallException::invalidResponse('A response item has a negative "amount".');
    }
    if (!is_string($amount) || !preg_match('/^\d{1,15}(\.\d{1,6})?$/', $amount)) {
      throw RemoteCallException::invalidResponse('A response item has an "amount" that is not a decimal number.');
    }
    $currency = $item['currency'] ?? NULL;
    if (!is_string($currency) || !preg_match('/^[A-Za-z]{3}$/', $currency)) {
      throw RemoteCallException::invalidResponse('A response item has no valid three-letter "currency".');
    }
    return PriceResponse::found(new Price($amount, strtoupper($currency)));
  }

}
