<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Plugin\Commerce\LiveAvailabilityProvider;

use Drupal\commerce_live_data\Attribute\LiveAvailabilityProvider;
use Drupal\commerce_live_data\Plugin\Commerce\FakeProviderTrait;
use Drupal\commerce_live_data\Plugin\Commerce\LiveProviderPluginBase;
use Drupal\commerce_live_data\Provider\AvailabilityResponse;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Answers availability from a table in its configuration, offline.
 */
#[LiveAvailabilityProvider(
  id: 'fake',
  label: new TranslatableMarkup('Fake (configured stock, for testing)'),
  description: new TranslatableMarkup('Answers from a stock table typed into its settings. For building and testing displays before the ERP is connected, and for rehearsing outages.'),
)]
class FakeAvailabilityProvider extends LiveProviderPluginBase implements LiveAvailabilityProviderInterface {

  use FakeProviderTrait;

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return [
      'availability' => [],
      'backorderable' => [],
      'simulate' => 'none',
      'batch_size' => 50,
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
   */
  public function fetchAvailability(array $requests): array {
    $this->simulateFailure();
    $by_sku = [];
    foreach ($this->configuration['availability'] as $row) {
      if (is_array($row) && isset($row['sku'], $row['location'], $row['quantity'])) {
        $by_sku[(string) $row['sku']][(string) $row['location']] = (string) $row['quantity'];
      }
    }
    $backorderable = array_map('strval', (array) $this->configuration['backorderable']);
    $responses = [];
    foreach ($requests as $key => $request) {
      $responses[$key] = isset($by_sku[$request->sku])
        ? new AvailabilityResponse(TRUE, $by_sku[$request->sku], in_array($request->sku, $backorderable, TRUE))
        : AvailabilityResponse::notFound();
    }
    return $responses;
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $lines = [];
    foreach ($this->configuration['availability'] as $row) {
      $lines[] = implode('|', [$row['sku'], $row['location'], $row['quantity']]);
    }
    $form['availability'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Stock'),
      '#description' => $this->t('One line per SKU and location: <code>SKU|location code|quantity available</code>. SKUs without a line are unknown to the provider.'),
      '#default_value' => implode("\n", $lines),
      '#rows' => 8,
    ];
    $form['backorderable'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Backorderable SKUs'),
      '#description' => $this->t('One SKU per line. These can be ordered when nothing is available.'),
      '#default_value' => implode("\n", (array) $this->configuration['backorderable']),
      '#rows' => 3,
    ];
    $form['simulate'] = $this->simulationElement();
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $this->validateSimulation($form_state);
    foreach (self::parseLines((string) $form_state->getValue('availability'), 3) as $line) {
      $parts = $line['parts'];
      $valid = count($parts) === 3 && $parts[0] !== '' && $parts[1] !== '' && mb_strlen($parts[1]) <= 64;
      if ($valid) {
        try {
          AvailabilityResponse::normalizeQuantity($parts[2]);
        }
        catch (\InvalidArgumentException) {
          $valid = FALSE;
        }
      }
      if (!$valid) {
        $form_state->setErrorByName('availability', (string) $this->t('Line @line is not "SKU|location code|quantity available".', ['@line' => $line['line']]));
        return;
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $rows = [];
    foreach (self::parseLines((string) $form_state->getValue('availability'), 3) as $line) {
      [$sku, $location, $quantity] = $line['parts'];
      $rows[] = [
        'sku' => $sku,
        'location' => $location,
        'quantity' => AvailabilityResponse::normalizeQuantity($quantity),
      ];
    }
    $backorderable = [];
    foreach (self::parseLines((string) $form_state->getValue('backorderable'), 1) as $line) {
      $backorderable[] = $line['parts'][0];
    }
    $this->configuration['availability'] = $rows;
    $this->configuration['backorderable'] = array_values(array_unique($backorderable));
    $this->configuration['simulate'] = (string) $form_state->getValue('simulate');
  }

}
