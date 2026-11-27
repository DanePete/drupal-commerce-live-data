<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Plugin\Commerce;

use Drupal\commerce_live_data\Event\HttpRequestEvent;
use Drupal\commerce_live_data\Event\HttpResponseEvent;
use Drupal\commerce_live_data\Event\LiveDataEvents;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\Core\Form\FormStateInterface;
use Drupal\key\KeyInterface;
use Drupal\remote_data_cache\Exception\OutboundUrlException;
use Drupal\remote_data_cache\Exception\RemoteCallException;
use Drupal\remote_data_cache\Http\JsonHttpClient;

/**
 * Configuration, authentication and transport for the HTTP JSON providers.
 *
 * Classes using this trait declare the $httpClient (JsonHttpClient),
 * $urlGuard (OutboundUrlGuard), $keyRepository (KeyRepositoryInterface) and
 * $eventDispatcher properties, and the $providerId property of
 * LiveProviderPluginBase.
 *
 * @see \Drupal\commerce_live_data\Plugin\Commerce\LivePriceProvider\HttpJsonPriceProvider
 * @see \Drupal\commerce_live_data\Plugin\Commerce\LiveAvailabilityProvider\HttpJsonAvailabilityProvider
 */
trait HttpJsonProviderTrait {

  /**
   * Returns the shared default configuration.
   *
   * @return array<string, mixed>
   *   The defaults.
   */
  protected function httpDefaultConfiguration(): array {
    return [
      'endpoint' => '',
      'auth_type' => 'bearer',
      'auth_key' => '',
      'auth_header' => 'X-Api-Key',
      'connect_timeout' => 1.0,
      'timeout' => 2.5,
      'max_response_bytes' => 1048576,
      'batch_size' => 50,
      'allow_private_network' => FALSE,
      'allow_http' => FALSE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getBatchSize(): int {
    return min(500, max(1, (int) $this->configuration['batch_size']));
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, string[]>
   *   The dependencies.
   */
  public function calculateDependencies(): array {
    $key = $this->configuration['auth_key'] !== '' ? $this->keyRepository->getKey((string) $this->configuration['auth_key']) : NULL;
    return $key instanceof KeyInterface ? ['config' => [$key->getConfigDependencyName()]] : [];
  }

  /**
   * {@inheritdoc}
   */
  public function onDependencyRemoval(array $dependencies): bool {
    $key_id = (string) $this->configuration['auth_key'];
    foreach ($dependencies['config'] ?? [] as $dependency) {
      if ($dependency instanceof KeyInterface && $dependency->id() === $key_id) {
        $this->configuration['auth_key'] = '';
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function checkConfiguration(): array {
    $problems = [];
    $endpoint = (string) $this->configuration['endpoint'];
    if ($endpoint === '') {
      $problems[] = 'No endpoint URL is configured.';
    }
    else {
      $parts = parse_url($endpoint);
      $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
      if ($scheme !== 'https' && !($scheme === 'http' && $this->configuration['allow_http'])) {
        $problems[] = 'The endpoint URL must use https (or http when allowed).';
      }
    }
    if ($this->configuration['auth_type'] !== 'none') {
      $key = $this->configuration['auth_key'] !== '' ? $this->keyRepository->getKey((string) $this->configuration['auth_key']) : NULL;
      if (!$key instanceof KeyInterface) {
        $problems[] = 'The authentication key is missing.';
      }
    }
    return $problems;
  }

  /**
   * Builds the shared configuration form elements.
   *
   * @param array<mixed> $form
   *   The subform.
   *
   * @return array<string, mixed>
   *   The subform.
   */
  protected function buildHttpConfigurationForm(array $form): array {
    $form['endpoint'] = [
      '#type' => 'url',
      '#title' => $this->t('Endpoint URL'),
      '#description' => $this->t('The provider receives a JSON POST in the format documented in the module README. Use https; the host must resolve to a public address unless private network addresses are allowed below.'),
      '#default_value' => $this->configuration['endpoint'],
      '#required' => TRUE,
      '#maxlength' => 2048,
    ];
    $form['auth_type'] = [
      '#type' => 'radios',
      '#title' => $this->t('Authentication'),
      '#options' => [
        'bearer' => $this->t('Bearer token (Authorization: Bearer …)'),
        'header' => $this->t('API key in a custom header'),
        'basic' => $this->t('HTTP Basic (key value "username:password", or a user/password key)'),
        'query' => $this->t('API key in a query parameter (added at request time, never stored in the URL)'),
        'none' => $this->t('None'),
      ],
      '#default_value' => $this->configuration['auth_type'],
    ];
    $form['auth_key'] = [
      '#type' => 'key_select',
      '#title' => $this->t('Key'),
      '#description' => $this->t('The secret is read from the Key module at request time and never stored in this configuration.'),
      '#default_value' => $this->configuration['auth_key'],
      '#empty_option' => $this->t('- Select a key -'),
      '#key_filters' => ['type_group' => 'authentication'],
      '#states' => [
        'invisible' => [':input[name$="[auth_type]"]' => ['value' => 'none']],
      ],
    ];
    $form['auth_header'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Header or query parameter name'),
      '#default_value' => $this->configuration['auth_header'],
      '#maxlength' => 64,
      '#states' => [
        'visible' => [':input[name$="[auth_type]"]' => [['value' => 'header'], ['value' => 'query']]],
      ],
    ];
    $form['limits'] = [
      '#type' => 'details',
      '#title' => $this->t('Timeouts and limits'),
      '#open' => TRUE,
      '#description' => $this->t('Every lookup that misses the cache waits for this provider, so keep these short. A slow provider is skipped by the circuit breaker; a short timeout is what keeps it from holding PHP workers.'),
    ];
    $form['limits']['connect_timeout'] = [
      '#type' => 'number',
      '#title' => $this->t('Connect timeout (seconds)'),
      '#default_value' => $this->configuration['connect_timeout'],
      '#min' => 0.1,
      '#max' => JsonHttpClient::MAX_TIMEOUT,
      '#step' => 0.1,
      '#required' => TRUE,
    ];
    $form['limits']['timeout'] = [
      '#type' => 'number',
      '#title' => $this->t('Total timeout (seconds)'),
      '#description' => $this->t('The whole call, connection included, at most @max seconds.', ['@max' => JsonHttpClient::MAX_TIMEOUT]),
      '#default_value' => $this->configuration['timeout'],
      '#min' => 0.1,
      '#max' => JsonHttpClient::MAX_TIMEOUT,
      '#step' => 0.1,
      '#required' => TRUE,
    ];
    $form['limits']['max_response_bytes'] = [
      '#type' => 'number',
      '#title' => $this->t('Largest response (bytes)'),
      '#default_value' => $this->configuration['max_response_bytes'],
      '#min' => 1024,
      '#max' => 10485760,
      '#required' => TRUE,
    ];
    $form['limits']['batch_size'] = [
      '#type' => 'number',
      '#title' => $this->t('Items per call'),
      '#description' => $this->t('Listings, carts and orders are looked up in batches of this size.'),
      '#default_value' => $this->configuration['batch_size'],
      '#min' => 1,
      '#max' => 500,
      '#required' => TRUE,
    ];
    $form['network'] = [
      '#type' => 'details',
      '#title' => $this->t('Network'),
      '#open' => (bool) ($this->configuration['allow_private_network'] || $this->configuration['allow_http']),
    ];
    $form['network']['allow_private_network'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Allow private network addresses'),
      '#description' => $this->t('Allow an endpoint on a private, loopback or link-local address, such as an ERP reached over a VPN. Leave off for providers on the public internet: it is what stops a changed endpoint from reaching internal services.'),
      '#default_value' => $this->configuration['allow_private_network'],
    ];
    $form['network']['allow_http'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Allow plain http'),
      '#description' => $this->t('Credentials and customer identifiers are sent unencrypted over http. Only for networks you control.'),
      '#default_value' => $this->configuration['allow_http'],
    ];
    return $form;
  }

  /**
   * Validates the shared configuration form elements.
   *
   * @param array<mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The subform state.
   */
  protected function validateHttpConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $values = $this->flattenHttpValues($form_state->getValues());
    if ($values['auth_type'] !== 'none' && $values['auth_key'] === '') {
      $form_state->setErrorByName('auth_key', (string) $this->t('Select the key that holds the credentials.'));
    }
    if (in_array($values['auth_type'], ['header', 'query'], TRUE) && !preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]{1,64}$/', $values['auth_header'])) {
      $form_state->setErrorByName('auth_header', (string) $this->t('The name may contain only letters, digits and the characters allowed in HTTP header names.'));
    }
    $query = (string) parse_url($values['endpoint'], PHP_URL_QUERY);
    parse_str($query, $parameters);
    foreach (array_keys($parameters) as $parameter) {
      if (preg_match('/(^|[_.-])(api[_-]?key|key|token|secret|password|passwd|pwd|signature|sig|auth|authorization|credentials?)$/i', (string) $parameter)) {
        // The URL is exported configuration; a credential belongs in Key.
        $form_state->setErrorByName('endpoint', (string) $this->t('The endpoint URL contains a parameter that looks like a credential (@name). Store the credential in a key and choose "API key in a query parameter" instead: the URL is exported with the configuration.', ['@name' => (string) $parameter]));
        break;
      }
    }
    if ($values['connect_timeout'] > $values['timeout']) {
      $form_state->setErrorByName('limits][connect_timeout', (string) $this->t('The connect timeout cannot be longer than the total timeout.'));
    }
    if ($values['endpoint'] !== '') {
      try {
        $this->urlGuard->check($values['endpoint'], $values['allow_private_network'], $values['allow_http']);
      }
      catch (OutboundUrlException $e) {
        if ($e->getCode() === OutboundUrlException::UNRESOLVABLE) {
          $this->messenger()->addWarning($this->t('The endpoint host name does not resolve right now. Lookups will fail until it does.'));
        }
        else {
          $form_state->setErrorByName('endpoint', $e->getMessage());
        }
      }
    }
  }

  /**
   * Saves the shared configuration form values.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The subform state.
   */
  protected function submitHttpConfigurationForm(FormStateInterface $form_state): void {
    foreach ($this->flattenHttpValues($form_state->getValues()) as $key => $value) {
      $this->configuration[$key] = $value;
    }
  }

  /**
   * Flattens and casts the submitted values.
   *
   * @param array<string, mixed> $values
   *   The subform values.
   *
   * @return array{endpoint: string, auth_type: string, auth_key: string, auth_header: string, connect_timeout: float, timeout: float, max_response_bytes: int, batch_size: int, allow_private_network: bool, allow_http: bool}
   *   The values.
   */
  protected function flattenHttpValues(array $values): array {
    $limits = is_array($values['limits'] ?? NULL) ? $values['limits'] : [];
    $network = is_array($values['network'] ?? NULL) ? $values['network'] : [];
    $auth_type = (string) ($values['auth_type'] ?? 'bearer');
    return [
      'endpoint' => trim((string) ($values['endpoint'] ?? '')),
      'auth_type' => in_array($auth_type, ['bearer', 'header', 'basic', 'query', 'none'], TRUE) ? $auth_type : 'bearer',
      'auth_key' => (string) ($values['auth_key'] ?? ''),
      'auth_header' => trim((string) ($values['auth_header'] ?? 'X-Api-Key')),
      'connect_timeout' => round((float) ($limits['connect_timeout'] ?? 1.0), 2),
      'timeout' => round((float) ($limits['timeout'] ?? 2.5), 2),
      'max_response_bytes' => (int) ($limits['max_response_bytes'] ?? 1048576),
      'batch_size' => (int) ($limits['batch_size'] ?? 50),
      'allow_private_network' => (bool) ($network['allow_private_network'] ?? FALSE),
      'allow_http' => (bool) ($network['allow_http'] ?? FALSE),
    ];
  }

  /**
   * Sends a JSON request to the endpoint and returns the decoded response.
   *
   * @param \Drupal\commerce_live_data\ProviderKind $kind
   *   Price or availability.
   * @param array<string, mixed> $body
   *   The request body.
   *
   * @return array<mixed>
   *   The response, after the HTTP_RESPONSE event.
   *
   * @throws \Drupal\remote_data_cache\Exception\RemoteCallException
   */
  protected function sendJson(ProviderKind $kind, array $body): array {
    $endpoint = (string) $this->configuration['endpoint'];
    if ($endpoint === '') {
      throw RemoteCallException::configuration('No endpoint URL is configured.');
    }
    $request_event = new HttpRequestEvent($kind, $this->providerId, $body);
    $this->eventDispatcher->dispatch($request_event, LiveDataEvents::HTTP_REQUEST);
    $auth = $this->authHeaders();
    $reserved = array_map('strtolower', array_keys($auth));
    $headers = [];
    foreach ($request_event->getHeaders() as $name => $value) {
      // Authentication wins over anything a subscriber set, whatever the
      // letter case (HTTP header names are case-insensitive).
      if (preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', (string) $name) && !preg_match('/[\r\n]/', $value) && !in_array(strtolower((string) $name), $reserved, TRUE)) {
        $headers[(string) $name] = $value;
      }
    }
    $headers = $auth + $headers;
    if ($this->configuration['auth_type'] === 'query') {
      $endpoint .= (str_contains($endpoint, '?') ? '&' : '?') . rawurlencode((string) $this->configuration['auth_header']) . '=' . rawurlencode($this->secret());
    }

    $data = $this->httpClient->postJson($endpoint, $request_event->getBody(), $headers, [
      'connect_timeout' => (float) $this->configuration['connect_timeout'],
      'timeout' => (float) $this->configuration['timeout'],
      'max_bytes' => (int) $this->configuration['max_response_bytes'],
      'allow_private_network' => (bool) $this->configuration['allow_private_network'],
      'allow_http' => (bool) $this->configuration['allow_http'],
    ]);

    $response_event = new HttpResponseEvent($kind, $this->providerId, $data);
    $this->eventDispatcher->dispatch($response_event, LiveDataEvents::HTTP_RESPONSE);
    return $response_event->getData();
  }

  /**
   * Builds the authentication headers from the configured key.
   *
   * @return array<string, string>
   *   The headers.
   *
   * @throws \Drupal\remote_data_cache\Exception\RemoteCallException
   *   When the key is missing or empty.
   */
  protected function authHeaders(): array {
    $type = (string) $this->configuration['auth_type'];
    if ($type === 'none' || $type === 'query') {
      return [];
    }
    $key = $this->configuration['auth_key'] !== '' ? $this->keyRepository->getKey((string) $this->configuration['auth_key']) : NULL;
    if (!$key instanceof KeyInterface) {
      throw RemoteCallException::configuration('The authentication key is missing.');
    }
    if ($type === 'basic') {
      $values = $key->getKeyValues();
      $credentials = isset($values['username'], $values['password']) && is_string($values['username']) && is_string($values['password'])
        ? $values['username'] . ':' . $values['password']
        : (string) $key->getKeyValue();
      $value = 'Basic ' . base64_encode($credentials);
      $secret = $credentials;
    }
    else {
      $secret = trim((string) $key->getKeyValue());
      $value = $type === 'bearer' ? 'Bearer ' . $secret : $secret;
    }
    if ($secret === '' || preg_match('/[\r\n]/', $value)) {
      throw RemoteCallException::configuration('The authentication key is empty or contains line breaks.');
    }
    $name = $type === 'header' ? (string) $this->configuration['auth_header'] : 'Authorization';
    return [$name => $value];
  }

  /**
   * Returns the configured key's value, for query parameter authentication.
   *
   * @throws \Drupal\remote_data_cache\Exception\RemoteCallException
   *   When the key is missing or empty.
   */
  protected function secret(): string {
    $key = $this->configuration['auth_key'] !== '' ? $this->keyRepository->getKey((string) $this->configuration['auth_key']) : NULL;
    $secret = $key instanceof KeyInterface ? trim((string) $key->getKeyValue()) : '';
    if ($secret === '') {
      throw RemoteCallException::configuration('The authentication key is missing or empty.');
    }
    return $secret;
  }

  /**
   * Returns the "items" list of a decoded response.
   *
   * @param array<mixed> $data
   *   The decoded response.
   *
   * @return list<array<string, mixed>>
   *   The items.
   *
   * @throws \Drupal\remote_data_cache\Exception\RemoteCallException
   *   When the response breaks the contract.
   */
  protected function responseItems(array $data): array {
    if (!isset($data['items']) || !is_array($data['items']) || !array_is_list($data['items'])) {
      throw RemoteCallException::invalidResponse('The response has no "items" list.');
    }
    $items = [];
    foreach ($data['items'] as $item) {
      if (!is_array($item) || !isset($item['id']) || !is_scalar($item['id'])) {
        throw RemoteCallException::invalidResponse('A response item has no "id".');
      }
      $items[] = $item;
    }
    return $items;
  }

}
