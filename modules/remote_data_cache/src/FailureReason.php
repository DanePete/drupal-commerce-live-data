<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Why a remote source produced no usable answer.
 *
 * These codes appear in logs, statistics and order item data. They describe
 * the failure without carrying any customer data.
 */
enum FailureReason: string {

  case Timeout = 'timeout';
  case Connection = 'connection';
  case HttpStatus = 'http_status';
  case InvalidResponse = 'invalid_response';
  case Configuration = 'configuration';
  case CircuitOpen = 'circuit_open';
  case ShortCircuit = 'short_circuit';
  case Budget = 'budget';
  case Slow = 'slow';
  case Error = 'error';

  /**
   * Whether this reason should count against the source's circuit breaker.
   *
   * Skips never count: they did not reach the source.
   */
  public function countsAsFailure(): bool {
    return $this !== self::CircuitOpen && $this !== self::ShortCircuit && $this !== self::Budget;
  }

  /**
   * Returns the description in English, for log messages.
   *
   * Logs are read by operators, not visitors; a translated reason would be
   * written in whichever language the triggering visitor used.
   */
  public function logLabel(): string {
    return $this->label()->getUntranslatedString();
  }

  /**
   * Returns a short human-readable description.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Timeout => new TranslatableMarkup('Timed out'),
      self::Connection => new TranslatableMarkup('Connection failed'),
      self::HttpStatus => new TranslatableMarkup('Error status from the remote system'),
      self::InvalidResponse => new TranslatableMarkup('Invalid response'),
      self::Configuration => new TranslatableMarkup('Misconfigured'),
      self::CircuitOpen => new TranslatableMarkup('Circuit open, call skipped'),
      self::ShortCircuit => new TranslatableMarkup('Failed earlier in this request, call skipped'),
      self::Budget => new TranslatableMarkup('Time budget spent, call skipped'),
      self::Slow => new TranslatableMarkup('Answered, but slower than the slow-call threshold'),
      self::Error => new TranslatableMarkup('Unexpected error'),
    };
  }

}
