<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data_test;

/**
 * Records provider calls in state, so tests in any process can count them.
 */
final class CallRecorder {

  /**
   * The state key.
   */
  public const string KEY = 'commerce_live_data_test.calls';

  /**
   * Records one call.
   *
   * @param string $kind
   *   The kind: "price" or "availability".
   * @param array<string, \Drupal\commerce_live_data\Provider\PriceRequest|\Drupal\commerce_live_data\Provider\AvailabilityRequest> $requests
   *   The requests.
   */
  public static function record(string $kind, array $requests): void {
    $state = \Drupal::state();
    $calls = $state->get(self::KEY, []);
    $first = reset($requests);
    $calls[] = [
      'kind' => $kind,
      'skus' => array_values(array_map(static fn ($request): string => $request->sku, $requests)),
      'quantities' => array_values(array_map(static fn ($request): string => property_exists($request, 'quantity') ? $request->quantity : '', $requests)),
      'customer' => $first ? $first->customerKey : NULL,
    ];
    $state->set(self::KEY, $calls);
  }

  /**
   * Returns the recorded calls.
   *
   * @return list<array{kind: string, skus: list<string>, quantities: list<string>, customer: string|null}>
   *   The calls.
   */
  public static function calls(?string $kind = NULL): array {
    \Drupal::state()->resetCache();
    $calls = \Drupal::state()->get(self::KEY, []);
    return array_values(array_filter($calls, static fn (array $call): bool => $kind === NULL || $call['kind'] === $kind));
  }

  /**
   * Forgets the recorded calls.
   */
  public static function reset(): void {
    \Drupal::state()->delete(self::KEY);
  }

}
