<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Plugin\Commerce\LivePriceProvider;

use Drupal\commerce_live_data\Attribute\LivePriceProvider;
use Drupal\commerce_live_data\Plugin\Commerce\FakeProviderTrait;
use Drupal\commerce_live_data\Plugin\Commerce\LiveProviderPluginBase;
use Drupal\commerce_live_data\Provider\PriceResponse;
use Drupal\commerce_price\Calculator;
use Drupal\commerce_price\Price;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Prices items from a table in its configuration, without any network call.
 *
 * Rows can be for one customer key or for everyone, and can start at a
 * minimum quantity (tiered prices). For an item and quantity the most
 * specific row wins: the customer's own row before the general one, then
 * the highest minimum quantity not above the quantity asked for.
 */
#[LivePriceProvider(
  id: 'fake',
  label: new TranslatableMarkup('Fake (configured prices, for testing)'),
  description: new TranslatableMarkup('Answers from a price table typed into its settings. For building and testing displays before the ERP is connected, and for rehearsing outages.'),
)]
class FakePriceProvider extends LiveProviderPluginBase implements LivePriceProviderInterface {

  use FakeProviderTrait;

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return [
      'currency_code' => 'USD',
      'prices' => [],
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
  public function fetchPrices(array $requests): array {
    $this->simulateFailure();
    $responses = [];
    foreach ($requests as $key => $request) {
      $row = $this->bestRow($request->sku, $request->customerKey, $request->quantity);
      $responses[$key] = $row === NULL
        ? PriceResponse::notFound()
        : PriceResponse::found(new Price($row['amount'], (string) $this->configuration['currency_code']));
    }
    return $responses;
  }

  /**
   * Finds the row that prices an item.
   *
   * @return array{sku: string, amount: string, customer: string, min_quantity: string}|null
   *   The row, or NULL when none applies.
   */
  protected function bestRow(string $sku, ?string $customer_key, string $quantity): ?array {
    $best = NULL;
    $best_rank = NULL;
    foreach ($this->configuration['prices'] as $row) {
      if (!is_array($row) || ($row['sku'] ?? NULL) !== $sku) {
        continue;
      }
      $row_customer = (string) ($row['customer'] ?? '');
      if ($row_customer !== '' && $row_customer !== $customer_key) {
        continue;
      }
      $min = (string) ($row['min_quantity'] ?? '1');
      if (Calculator::compare($min, $quantity) > 0) {
        continue;
      }
      $rank = [$row_customer !== '' ? 1 : 0, $min];
      if ($best_rank === NULL || $rank[0] > $best_rank[0] || ($rank[0] === $best_rank[0] && Calculator::compare($rank[1], $best_rank[1]) > 0)) {
        $best = [
          'sku' => $sku,
          'amount' => (string) $row['amount'],
          'customer' => $row_customer,
          'min_quantity' => $min,
        ];
        $best_rank = $rank;
      }
    }
    return $best;
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $lines = [];
    foreach ($this->configuration['prices'] as $row) {
      $lines[] = implode('|', [$row['sku'], $row['amount'], $row['customer'] ?? '', $row['min_quantity'] ?? '1']);
    }
    $form['currency_code'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Currency code'),
      '#description' => $this->t('The currency every configured price is in. Prices in a currency other than the store default are rejected as invalid, which is a way to test that safeguard.'),
      '#default_value' => $this->configuration['currency_code'],
      '#size' => 3,
      '#maxlength' => 3,
      '#required' => TRUE,
    ];
    $form['prices'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Prices'),
      '#description' => $this->t('One price per line: <code>SKU|amount|customer key|minimum quantity</code>. Leave the customer key empty for a price that applies to everyone, and the minimum quantity empty for 1. SKUs without a line have no live price.'),
      '#default_value' => implode("\n", $lines),
      '#rows' => 8,
    ];
    $form['simulate'] = $this->simulationElement();
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $this->validateSimulation($form_state);
    if (!preg_match('/^[A-Za-z]{3}$/', trim((string) $form_state->getValue('currency_code')))) {
      $form_state->setErrorByName('currency_code', (string) $this->t('Enter a three-letter currency code.'));
    }
    foreach (self::parseLines((string) $form_state->getValue('prices'), 4) as $line) {
      [$sku, $amount] = $line['parts'] + ['', ''];
      $min = $line['parts'][3] ?? '';
      if ($sku === '' || count($line['parts']) > 4
        || !preg_match('/^\d{1,15}(\.\d{1,6})?$/', $amount)
        || ($min !== '' && (!is_numeric($min) || (float) $min <= 0))) {
        $form_state->setErrorByName('prices', (string) $this->t('Line @line is not "SKU|amount|customer key|minimum quantity" with a non-negative amount and a positive minimum quantity.', ['@line' => $line['line']]));
        return;
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $prices = [];
    foreach (self::parseLines((string) $form_state->getValue('prices'), 4) as $line) {
      $parts = $line['parts'] + ['', '', '', ''];
      $prices[] = [
        'sku' => $parts[0],
        'amount' => $parts[1],
        'customer' => $parts[2],
        'min_quantity' => $parts[3] === '' ? '1' : Calculator::trim($parts[3]),
      ];
    }
    $this->configuration['currency_code'] = strtoupper(trim((string) $form_state->getValue('currency_code')));
    $this->configuration['prices'] = $prices;
    $this->configuration['simulate'] = (string) $form_state->getValue('simulate');
  }

}
