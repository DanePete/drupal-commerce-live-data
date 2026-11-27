<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data_test\EventSubscriber;

use Drupal\commerce_live_data\Event\FallbackEvent;
use Drupal\commerce_live_data\Event\LiveDataEvents;
use Drupal\Core\State\StateInterface;
use Drupal\remote_data_cache\Event\CircuitStateEvent;
use Drupal\remote_data_cache\Event\RemoteDataEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Records fallback and circuit events in state.
 */
final class EventRecorder implements EventSubscriberInterface {

  /**
   * The state key.
   */
  public const string KEY = 'commerce_live_data_test.events';

  /**
   * Constructs a new EventRecorder.
   */
  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      LiveDataEvents::FALLBACK => 'onFallback',
      RemoteDataEvents::CIRCUIT_STATE => 'onCircuitState',
    ];
  }

  /**
   * Records a fallback.
   */
  public function onFallback(FallbackEvent $event): void {
    $this->record([
      'event' => 'fallback',
      'kind' => $event->kind->value,
      'provider' => $event->providerId,
      'purpose' => $event->purpose->value,
      'reason' => $event->reason->value,
      'skus' => $event->skus,
      'order' => $event->order?->id(),
      'kept' => $event->kept,
    ]);
  }

  /**
   * Records a circuit change.
   */
  public function onCircuitState(CircuitStateEvent $event): void {
    $this->record([
      'event' => 'circuit',
      'source' => $event->source->getSourceKey(),
      'from' => $event->previous->value,
      'to' => $event->current->value,
      'failures' => $event->failures,
    ]);
  }

  /**
   * Appends an entry.
   *
   * @param array<string, mixed> $entry
   *   The entry.
   */
  protected function record(array $entry): void {
    $events = $this->state->get(self::KEY, []);
    $events[] = $entry;
    $this->state->set(self::KEY, $events);
  }

}
