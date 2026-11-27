<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Form;

use Drupal\commerce_live_data\CustomerKeyResolverInterface;
use Drupal\commerce_live_data\Entity\AvailabilityProviderInterface;
use Drupal\commerce_live_data\Entity\PriceProviderInterface;
use Drupal\commerce_live_data\Entity\ProviderInterface;
use Drupal\commerce_live_data\Provider\AvailabilityRequest;
use Drupal\commerce_live_data\Provider\AvailabilityResponse;
use Drupal\commerce_live_data\Provider\PriceRequest;
use Drupal\commerce_live_data\Provider\PriceResponse;
use Drupal\commerce_price\Calculator;
use Drupal\commerce_store\CurrentStoreInterface;
use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\remote_data_cache\Exception\RemoteCallException;
use Drupal\remote_data_cache\Exception\RemoteCallSkippedException;
use Drupal\remote_data_cache\RemoteCallInvoker;

/**
 * Runs one lookup against a provider and shows the parsed answer.
 *
 * The call bypasses the cache and the circuit breaker, so it is the way to
 * confirm that a provider recovered. It still has the provider's timeouts
 * and is counted in the statistics. Only the parsed answer is shown, never
 * the raw response, and nothing typed here is logged.
 */
class ProviderTestForm extends EntityForm {

  /**
   * Constructs a new ProviderTestForm.
   *
   * Services are protected, not readonly: the form can be serialized.
   */
  public function __construct(
    protected RemoteCallInvoker $invoker,
    protected CurrentStoreInterface $currentStore,
    protected CustomerKeyResolverInterface $customerKeys,
  ) {}

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function form(array $form, FormStateInterface $form_state): array {
    $provider = $this->entity;
    assert($provider instanceof ProviderInterface);
    $form['#title'] = $this->t('Test %label', ['%label' => (string) $provider->label()]);
    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Sends one lookup straight to the provider, even while its circuit is open, and shows the answer and the time it took. Nothing is cached and no breaker state changes.') . '</p>',
    ];
    $form['sku'] = [
      '#type' => 'textfield',
      '#title' => $this->t('SKU'),
      '#required' => TRUE,
      '#maxlength' => 255,
    ];
    $form['customer_key'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Customer key'),
      '#description' => $provider->variesByCustomer()
        ? $this->t('The key the provider knows the customer by. Leave empty to send no customer.')
        : $this->t('This provider does not vary by customer, so no key is sent.'),
      '#maxlength' => 255,
      '#disabled' => !$provider->variesByCustomer(),
    ];
    if ($provider instanceof PriceProviderInterface) {
      $form['quantity'] = [
        '#type' => 'number',
        '#title' => $this->t('Quantity'),
        '#default_value' => 1,
        '#min' => 0.000001,
        '#step' => 'any',
        '#required' => TRUE,
      ];
    }
    $result = $form_state->get('result');
    if (is_array($result)) {
      $form['result'] = [
        '#type' => 'details',
        '#title' => $this->t('Result'),
        '#open' => TRUE,
        '#weight' => 100,
        'table' => [
          '#type' => 'table',
          '#header' => [$this->t('Item'), $this->t('Value')],
          '#rows' => $result,
        ],
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The actions.
   */
  protected function actions(array $form, FormStateInterface $form_state): array {
    return [
      'submit' => [
        '#type' => 'submit',
        '#value' => $this->t('Run lookup'),
        '#submit' => ['::runLookup'],
        '#button_type' => 'primary',
      ],
    ];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    if (isset($form['quantity'])) {
      $quantity = (string) $form_state->getValue('quantity');
      if (!is_numeric($quantity) || Calculator::compare($quantity, '0') <= 0) {
        $form_state->setErrorByName('quantity', $this->t('Enter a quantity above zero.'));
      }
    }
  }

  /**
   * Calls the provider and stores the parsed result for display.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function runLookup(array &$form, FormStateInterface $form_state): void {
    $provider = $this->entity;
    assert($provider instanceof ProviderInterface);
    $form_state->setRebuild();
    $store = $this->currentStore->getStore();
    if ($store === NULL) {
      $form_state->set('result', [[$this->t('Outcome'), $this->t('No store exists, so there is nothing to price for.')]]);
      return;
    }
    $sku = trim((string) $form_state->getValue('sku'));
    $customer_key = trim((string) $form_state->getValue('customer_key'));
    $customer_key = $provider->variesByCustomer() && $customer_key !== '' ? $customer_key : NULL;
    $hash = $customer_key === NULL ? '*' : $this->customerKeys->hashCustomerKey($customer_key);
    $rows = [];
    $started = hrtime(TRUE);
    try {
      if ($provider instanceof PriceProviderInterface) {
        $quantity = Calculator::trim((string) $form_state->getValue('quantity'));
        $request = new PriceRequest(0, $sku, $quantity, $customer_key, $hash, (string) $store->id(), (string) $store->uuid(), (string) $store->getDefaultCurrencyCode());
        $plugin = $provider->getPlugin();
        $responses = $this->invoker->invoke($provider, static fn (): array => $plugin->fetchPrices([$request->key() => $request]), TRUE);
        $response = $responses[$request->key()] ?? PriceResponse::notFound();
        $rows[] = [
          $this->t('Outcome'),
          $response->isFound() ? $this->t('Price found') : $this->t('No price for this item'),
        ];
        if ($response->price !== NULL) {
          $rows[] = [$this->t('Price'), $response->price->getNumber() . ' ' . $response->price->getCurrencyCode()];
          if ($response->price->getCurrencyCode() !== $request->currencyCode) {
            $rows[] = [
              $this->t('Warning'),
              $this->t('The store currency is @currency; a price in another currency is never used.', ['@currency' => $request->currencyCode]),
            ];
          }
        }
      }
      elseif ($provider instanceof AvailabilityProviderInterface) {
        $request = new AvailabilityRequest(0, $sku, $customer_key, $hash, (string) $store->id(), (string) $store->uuid());
        $plugin = $provider->getPlugin();
        $responses = $this->invoker->invoke($provider, static fn (): array => $plugin->fetchAvailability([$request->key() => $request]), TRUE);
        $response = $responses[$request->key()] ?? AvailabilityResponse::notFound();
        $rows[] = [
          $this->t('Outcome'),
          $response->found ? $this->t('Item known') : $this->t('Item unknown to the provider'),
        ];
        foreach ($response->quantities as $code => $quantity) {
          $rows[] = [$this->t('Location @code', ['@code' => $code]), $quantity];
        }
        if ($response->found) {
          $rows[] = [$this->t('Backorderable'), $response->backorderable ? $this->t('Yes') : $this->t('No')];
        }
      }
    }
    catch (RemoteCallSkippedException | RemoteCallException $e) {
      $rows[] = [$this->t('Outcome'), $this->t('Failed: @reason', ['@reason' => $e->reason->label()])];
      $rows[] = [$this->t('Detail'), $e->getMessage()];
    }
    $elapsed = (int) round(((int) hrtime(TRUE) - (int) $started) / 1_000_000);
    $rows[] = [$this->t('Time'), $this->t('@ms ms', ['@ms' => $elapsed])];
    $form_state->set('result', $rows);
  }

}
