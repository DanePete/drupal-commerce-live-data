<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data;

use Drupal\commerce_live_data\Event\LiveDataEvents;
use Drupal\commerce_live_data\Event\PriceCurrencyEvent;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Decides the currency live prices are requested in.
 *
 * The store's default currency, unless a PRICE_CURRENCY subscriber chooses
 * another. Resolved once per account and store per request, and again after
 * a minute in a long-running process.
 */
final class PriceCurrencyResolver {

  /**
   * Resolved currencies and contexts, keyed by account and store.
   *
   * @var array<string, array{currency: string, contexts: string[], at: int}>
   */
  protected array $resolved = [];

  /**
   * How long a resolved currency is reused in one process, in seconds.
   */
  protected const int MEMO_MAX_AGE = 60;

  /**
   * Constructs a new PriceCurrencyResolver.
   */
  public function __construct(
    protected EventDispatcherInterface $eventDispatcher,
    protected EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'logger.channel.commerce_live_data')]
    protected LoggerInterface $logger,
    protected TimeInterface $time,
  ) {}

  /**
   * Returns the currency code for an account in a store.
   */
  public function getCurrencyCode(AccountInterface $account, StoreInterface $store): string {
    return $this->resolve($account, $store)['currency'];
  }

  /**
   * Returns the cache contexts the currency depends on.
   *
   * @return string[]
   *   Cache context IDs; empty on single-currency stores.
   */
  public function getCacheContexts(AccountInterface $account, StoreInterface $store): array {
    return $this->resolve($account, $store)['contexts'];
  }

  /**
   * Forgets resolved currencies, for long-running processes and tests.
   */
  public function reset(): void {
    $this->resolved = [];
  }

  /**
   * Resolves and remembers the currency.
   *
   * @return array{currency: string, contexts: string[], at: int}
   *   The currency, its cache contexts, and when it was resolved.
   */
  protected function resolve(AccountInterface $account, StoreInterface $store): array {
    $key = $account->id() . ':' . $store->id();
    $now = $this->time->getCurrentTime();
    if (!isset($this->resolved[$key]) || $now - $this->resolved[$key]['at'] > self::MEMO_MAX_AGE) {
      $event = new PriceCurrencyEvent($account, $store, (string) $store->getDefaultCurrencyCode());
      $this->eventDispatcher->dispatch($event, LiveDataEvents::PRICE_CURRENCY);
      $currency = $event->getCurrencyCode();
      $default = (string) $store->getDefaultCurrencyCode();
      if ($currency !== $default && (!preg_match('/^[A-Z]{3}$/', $currency) || $this->entityTypeManager->getStorage('commerce_currency')->load($currency) === NULL)) {
        // A currency Commerce does not know cannot be formatted or charged;
        // the store's is used and the subscriber's mistake is logged.
        $this->logger->warning('A PRICE_CURRENCY subscriber chose the currency @currency, which is not one of the site\'s currencies; @default is used instead.', [
          '@currency' => $currency,
          '@default' => $default,
        ]);
        $currency = $default;
      }
      $this->resolved[$key] = [
        'currency' => $currency,
        'contexts' => $event->getCacheContexts(),
        'at' => $now,
      ];
    }
    return $this->resolved[$key];
  }

}
