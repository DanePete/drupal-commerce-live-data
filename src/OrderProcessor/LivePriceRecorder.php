<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\OrderProcessor;

use Drupal\commerce_live_data\Event\FallbackEvent;
use Drupal\commerce_live_data\Event\LiveDataEvents;
use Drupal\commerce_live_data\LivePriceManager;
use Drupal\commerce_live_data\LookupPurpose;
use Drupal\commerce_live_data\LookupSource;
use Drupal\commerce_live_data\LookupStatus;
use Drupal\commerce_live_data\OrganizationResolver;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\OrderProcessorInterface;
use Drupal\commerce_price\Calculator;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\remote_data_cache\FailureReason;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Records on each order item where its price came from.
 *
 * Runs after Commerce resolved the prices of a refresh. Each live-priced item
 * gets a 'commerce_live_data_price' data record: the source ('live', 'kept',
 * 'held', 'fallback', 'not_found' or 'overridden' when another resolver set
 * a different price), the provider, the live amount, the amount charged and
 * when the provider produced the live amount. This is the audit trail for
 * "which price did we charge and why"; the "keep last" policy and the
 * placement check read it. One FALLBACK event per provider and refresh
 * carries the order.
 */
final class LivePriceRecorder implements OrderProcessorInterface {

  /**
   * Constructs a new LivePriceRecorder.
   */
  public function __construct(
    protected LivePriceManager $prices,
    protected EventDispatcherInterface $eventDispatcher,
    protected OrganizationResolver $organizations,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function process(OrderInterface $order): void {
    $store = $order->getStore();
    if ($store === NULL) {
      return;
    }
    $customer = $order->getCustomer();
    $organization = $this->organizations->fromOrder($order);
    $cids = [];
    $fallbacks = [];
    foreach ($order->getItems() as $order_item) {
      $variation = $order_item->getPurchasedEntity();
      if ($order_item->isUnitPriceOverridden()) {
        $record = $order_item->getData(LivePriceManager::ORDER_ITEM_DATA_KEY);
        $charged = $order_item->getUnitPrice();
        if (is_array($record) && $charged !== NULL) {
          // Priced by the provider once, then given a price by hand: the line
          // no longer carries the provider's price, and must not count as
          // live (or as a fallback that refuses checkout).
          $record['source'] = 'overridden';
          $record['manual'] = TRUE;
          $record['charged'] = $charged->getNumber();
          $record['charged_currency'] = $charged->getCurrencyCode();
          $order_item->setData(LivePriceManager::ORDER_ITEM_DATA_KEY, $record);
        }
        continue;
      }
      if (!$variation instanceof ProductVariationInterface) {
        continue;
      }
      $quantity = (string) $order_item->getQuantity();
      $cid = $this->prices->getLookupId($variation, $quantity, $customer, $store, $organization);
      $lookup = $cid !== NULL ? $this->prices->getTransactionLookup($cid) : NULL;
      if ($cid === NULL || $lookup === NULL) {
        if ($order_item->getData(LivePriceManager::ORDER_ITEM_DATA_KEY) !== NULL) {
          // No longer live-priced (provider removed, customer changed).
          $order_item->unsetData(LivePriceManager::ORDER_ITEM_DATA_KEY);
        }
        continue;
      }
      $cids[] = $cid;
      $record = [
        'source' => 'not_found',
        'provider' => (string) $lookup->providerId,
        'quantity' => is_numeric($quantity) ? Calculator::trim($quantity) : '1',
      ];
      if ($lookup->source === LookupSource::Held && $lookup->price !== NULL) {
        $record['source'] = 'held';
        $record['reason'] = ($lookup->reason ?? FailureReason::Error)->value;
      }
      elseif ($lookup->status === LookupStatus::Found && $lookup->price !== NULL) {
        $record['source'] = 'live';
        $record['amount'] = $lookup->price->getNumber();
        $record['currency'] = $lookup->price->getCurrencyCode();
        $record['fetched'] = (int) $lookup->fetchedAt;
      }
      elseif ($lookup->status->isFailure()) {
        $reason = $lookup->reason ?? FailureReason::Error;
        $kept = $lookup->source === LookupSource::Kept && $lookup->price !== NULL;
        $record['source'] = $kept ? 'kept' : 'fallback';
        $record['reason'] = $reason->value;
        if ($kept) {
          $record['amount'] = $lookup->price->getNumber();
          $record['currency'] = $lookup->price->getCurrencyCode();
          $record['fetched'] = (int) $lookup->fetchedAt;
        }
        $group = $lookup->providerId . ':' . $reason->value . ':' . ($kept ? 'kept' : 'catalog');
        $fallbacks[$group]['provider'] = (string) $lookup->providerId;
        $fallbacks[$group]['reason'] = $reason;
        $fallbacks[$group]['kept'] = $kept;
        $fallbacks[$group]['skus'][] = (string) $variation->getSku();
      }
      $charged = $order_item->getUnitPrice();
      if ($charged !== NULL) {
        $record['charged'] = $charged->getNumber();
        $record['charged_currency'] = $charged->getCurrencyCode();
        if ($record['source'] === 'live' && $lookup->price !== NULL
          && ($charged->getCurrencyCode() !== $lookup->price->getCurrencyCode() || !$charged->equals($lookup->price))) {
          // A resolver ahead of this module's set the price (perhaps in
          // another currency, which Price::equals() would throw on).
          $record['source'] = 'overridden';
        }
      }
      $order_item->setData(LivePriceManager::ORDER_ITEM_DATA_KEY, $record);
    }
    $this->prices->release($cids);

    foreach ($fallbacks as $fallback) {
      $this->eventDispatcher->dispatch(new FallbackEvent(
        ProviderKind::Price,
        $fallback['provider'],
        LookupPurpose::Transaction,
        $fallback['reason'],
        $fallback['skus'],
        $order,
        $fallback['kept'],
      ), LiveDataEvents::FALLBACK);
    }
  }

}
