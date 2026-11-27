<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data_test\EventSubscriber;

use Drupal\Core\State\StateInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Makes the fragment endpoint fail on demand, to test the browser fallback.
 */
final class FragmentBreaker implements EventSubscriberInterface {

  /**
   * The state key that switches the failure on.
   */
  public const string KEY = 'commerce_live_data_test.break_fragments';

  /**
   * Constructs a new FragmentBreaker.
   */
  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After routing (priority 32), before the controller.
    return [KernelEvents::REQUEST => ['onRequest', 30]];
  }

  /**
   * Answers fragment requests with a server error while switched on.
   */
  public function onRequest(RequestEvent $event): void {
    if ($event->getRequest()->attributes->get('_route') === 'commerce_live_data.fragments' && $this->state->get(self::KEY)) {
      $event->setResponse(new Response('Server error', 500));
    }
  }

}
