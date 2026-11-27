<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Form;

use Drupal\commerce_live_data\Entity\ProviderInterface;
use Drupal\Core\Entity\EntityConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\remote_data_cache\CircuitBreaker;
use Drupal\remote_data_cache\CircuitState;
use Drupal\remote_data_cache\RemoteCallInvoker;

/**
 * Closes a provider's circuit breaker by hand.
 *
 * For after the provider is fixed, when waiting for the next probe is not
 * wanted. If the provider is still failing the circuit opens again after the
 * configured number of failures.
 */
class CircuitResetForm extends EntityConfirmFormBase {

  /**
   * Constructs a new CircuitResetForm.
   *
   * Services are protected, not readonly: the form can be serialized.
   */
  public function __construct(
    protected CircuitBreaker $circuitBreaker,
    protected RemoteCallInvoker $invoker,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Reset the circuit breaker of %label?', ['%label' => (string) $this->entity->label()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    $provider = $this->entity;
    assert($provider instanceof ProviderInterface);
    $record = $this->circuitBreaker->getRecord($provider);
    $state = $record['state'] === CircuitState::Closed
      ? $this->t('The circuit is closed: calls are going through.')
      : $this->formatPlural($record['failures'], 'The circuit is @state after 1 failure in a row.', 'The circuit is @state after @count failures in a row.', [
        '@state' => $record['state']->label(),
      ]);
    return $this->t('@state Resetting closes it and clears the failure count, so the next lookup calls the provider again.', ['@state' => $state]);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Reset circuit breaker');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('commerce_live_data.status');
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $provider = $this->entity;
    assert($provider instanceof ProviderInterface);
    $this->circuitBreaker->reset($provider);
    $this->invoker->reset();
    $this->messenger()->addStatus($this->t('The circuit breaker of %label is closed.', ['%label' => (string) $provider->label()]));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
