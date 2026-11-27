<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Plugin\Commerce;

use Drupal\Core\Form\FormStateInterface;
use Drupal\remote_data_cache\Exception\RemoteCallException;

/**
 * Outage simulation shared by the fake providers.
 *
 * The fakes answer from their configuration without any network call, so
 * a site can be built, demonstrated and tested before the ERP is reachable,
 * and so an outage can be rehearsed on purpose.
 */
trait FakeProviderTrait {

  /**
   * Returns the outage simulation options.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   The options.
   */
  protected function simulationOptions(): array {
    return [
      'none' => $this->t('Answer normally'),
      'error' => $this->t('Fail with an HTTP 503 error'),
      'timeout' => $this->t('Fail with a timeout (returns at once)'),
      'invalid' => $this->t('Fail with an invalid response'),
    ];
  }

  /**
   * Builds the simulation element.
   *
   * @return array<string, mixed>
   *   The form element.
   */
  protected function simulationElement(): array {
    return [
      '#type' => 'radios',
      '#title' => $this->t('Simulate'),
      '#description' => $this->t('Rehearse an outage: every call fails the chosen way, so fallbacks and the circuit breaker can be seen working.'),
      '#options' => $this->simulationOptions(),
      '#default_value' => $this->configuration['simulate'],
    ];
  }

  /**
   * Throws the configured simulated failure, if any.
   *
   * @throws \Drupal\remote_data_cache\Exception\RemoteCallException
   */
  protected function simulateFailure(): void {
    match ($this->configuration['simulate']) {
      'error' => throw RemoteCallException::httpStatus(503),
      'timeout' => throw RemoteCallException::timeout('Simulated timeout.'),
      'invalid' => throw RemoteCallException::invalidResponse('Simulated invalid response.'),
      default => NULL,
    };
  }

  /**
   * Parses "a|b|c" lines from a textarea.
   *
   * @param string $text
   *   The text.
   * @param int $max_parts
   *   The most parts a line may have.
   *
   * @return list<array{line: int, parts: list<string>}>
   *   The non-empty lines, split and trimmed.
   */
  protected static function parseLines(string $text, int $max_parts): array {
    $lines = [];
    foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $number => $line) {
      $line = trim($line);
      if ($line === '') {
        continue;
      }
      $parts = array_map('trim', explode('|', $line, $max_parts + 1));
      $lines[] = ['line' => $number + 1, 'parts' => $parts];
    }
    return $lines;
  }

  /**
   * Validates the simulation value.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The subform state.
   */
  protected function validateSimulation(FormStateInterface $form_state): void {
    if (!array_key_exists((string) $form_state->getValue('simulate'), $this->simulationOptions())) {
      $form_state->setErrorByName('simulate', (string) $this->t('Choose how the fake provider answers.'));
    }
  }

}
