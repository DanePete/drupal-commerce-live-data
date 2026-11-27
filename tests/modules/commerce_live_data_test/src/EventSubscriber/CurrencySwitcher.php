<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data_test\EventSubscriber;

use Drupal\commerce_live_data\Event\LiveDataEvents;
use Drupal\commerce_live_data\Event\PriceCurrencyEvent;
use Drupal\Core\State\StateInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Prices chosen accounts in another currency, like a multi-currency store.
 *
 * State holds currency codes keyed by account ID; the currency then depends
 * on the user, so the subscriber names the "user" cache context.
 */
final class CurrencySwitcher implements EventSubscriberInterface {

  /**
   * The state key holding currency codes keyed by account ID.
   */
  public const string KEY = 'commerce_live_data_test.currency';

  /**
   * Constructs a new CurrencySwitcher.
   */
  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [LiveDataEvents::PRICE_CURRENCY => 'onPriceCurrency'];
  }

  /**
   * Switches the currency for the configured accounts.
   */
  public function onPriceCurrency(PriceCurrencyEvent $event): void {
    $currencies = (array) $this->state->get(self::KEY, []);
    if ($currencies === []) {
      return;
    }
    $event->addCacheContexts(['user']);
    $currency = $currencies[(string) $event->account->id()] ?? NULL;
    if (is_string($currency)) {
      $event->setCurrencyCode($currency);
    }
  }

}
