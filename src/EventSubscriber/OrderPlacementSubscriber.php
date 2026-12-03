<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\EventSubscriber;

use Drupal\commerce_live_data\LivePriceManager;
use Drupal\commerce_live_data\LookupPurpose;
use Drupal\commerce_live_data\LookupStatus;
use Drupal\commerce_live_data\OrganizationResolver;
use Drupal\commerce_live_data\ProviderRepository;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\state_machine\Event\WorkflowTransitionEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Checks old prices at placement and flags orders not priced live.
 *
 * Commerce stops refreshing an order when it is locked for payment and when
 * it is placed, so the prices on it are whatever the last refresh wrote.
 * At placement, any live price older than its provider's placement window
 * is asked of the provider again. The price is never changed after the fact
 * (the customer may already have paid it): a price that moved, or could not
 * be checked, is recorded and logged for staff to review.
 *
 * Every placed order with live-priced lines gets a 'commerce_live_data' data
 * record (shown on the order page) counting where its prices came from, and
 * a warning is logged when any line was not priced live.
 */
final class OrderPlacementSubscriber implements EventSubscriberInterface {

  /**
   * The order data key holding the summary.
   */
  public const string ORDER_DATA_KEY = 'commerce_live_data';

  /**
   * Price sources that are not the provider's current answer.
   */
  public const array NOT_LIVE = ['kept', 'held', 'fallback', 'not_found'];

  /**
   * Constructs a new OrderPlacementSubscriber.
   */
  public function __construct(
    #[Autowire(service: 'logger.channel.commerce_live_data')]
    protected LoggerInterface $logger,
    protected LivePriceManager $prices,
    protected ProviderRepository $providers,
    protected OrganizationResolver $organizations,
    protected TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return ['commerce_order.place.pre_transition' => ['onPlace', -100]];
  }

  /**
   * Re-validates old prices and records how the order was priced.
   */
  public function onPlace(WorkflowTransitionEvent $event): void {
    $order = $event->getEntity();
    if (!$order instanceof OrderInterface) {
      return;
    }
    $validation = $this->validatePrices($order);
    $counts = ['live' => 0, 'overridden' => 0, 'kept' => 0, 'held' => 0, 'fallback' => 0, 'not_found' => 0];
    foreach ($order->getItems() as $order_item) {
      $record = $order_item->getData(LivePriceManager::ORDER_ITEM_DATA_KEY);
      $source = is_array($record) ? (string) ($record['source'] ?? '') : '';
      if (isset($counts[$source])) {
        $counts[$source]++;
      }
    }
    if (array_sum($counts) === 0) {
      return;
    }
    $data = ['price_sources' => $counts];
    if ($validation !== NULL) {
      $data['price_validation'] = $validation;
    }
    $order->setData(self::ORDER_DATA_KEY, $data);
    $context = ['@order' => $order->id()];
    if ($counts['fallback'] > 0 || $counts['kept'] > 0 || $counts['held'] > 0) {
      $this->logger->warning('Order @order was placed while live prices were unavailable: @fallback item(s) priced from the catalog, @kept item(s) at an earlier live price, @held item(s) held at their earlier price to keep one currency. Review it before fulfillment.', $context + [
        '@fallback' => $counts['fallback'],
        '@kept' => $counts['kept'],
        '@held' => $counts['held'],
      ]);
    }
    if ($counts['not_found'] > 0) {
      $this->logger->warning('Order @order was placed with catalog prices for items the live provider has no price for: @count item(s). Review it before fulfillment.', $context + [
        '@count' => $counts['not_found'],
      ]);
    }
  }

  /**
   * Asks the provider again about live prices older than its window.
   *
   * @return array{validated: int, changed: int, unchecked: int}|null
   *   Counts, or NULL when no price needed checking.
   */
  protected function validatePrices(OrderInterface $order): ?array {
    $store = $order->getStore();
    if ($store === NULL) {
      return NULL;
    }
    $customer = $order->getCustomer();
    $organization = $this->organizations->fromOrder($order);
    $now = $this->time->getCurrentTime();
    $stale = [];
    foreach ($order->getItems() as $order_item) {
      $variation = $order_item->getPurchasedEntity();
      $record = $order_item->getData(LivePriceManager::ORDER_ITEM_DATA_KEY);
      // A price set by hand is the staff's decision, not the provider's.
      $checkable = is_array($record) && in_array($record['source'] ?? NULL, ['live', 'kept', 'overridden'], TRUE) && empty($record['manual']);
      if (!$variation instanceof ProductVariationInterface || !$checkable) {
        continue;
      }
      $provider = $this->providers->getPriceProvider($variation);
      if ($provider !== NULL && $provider->isPlacementCheckDue((int) ($record['fetched'] ?? 0), $now)) {
        $stale[] = [$order_item, $variation, $record];
      }
    }
    if ($stale === []) {
      return NULL;
    }
    $items = [];
    foreach ($stale as [$order_item, $variation]) {
      $items[] = [$variation, (string) $order_item->getQuantity(), $customer, $store, $organization];
    }
    $this->prices->prefetch($items, LookupPurpose::Transaction);
    $counts = ['validated' => 0, 'changed' => 0, 'unchecked' => 0];
    foreach ($stale as [$order_item, $variation, $record]) {
      assert($order_item instanceof OrderItemInterface);
      $lookup = $this->prices->lookup($variation, (string) $order_item->getQuantity(), $customer, $store, LookupPurpose::Transaction, $organization);
      $charged = $order_item->getUnitPrice();
      // The live price recorded for the line, not the price charged: a line
      // another resolver priced ("overridden") differs from the live price
      // by design, and only a move of the live price itself is a change.
      $recorded = isset($record['amount'], $record['currency']) && is_numeric($record['amount']) && preg_match('/^[A-Z]{3}$/', (string) $record['currency'])
        ? new Price((string) $record['amount'], (string) $record['currency'])
        : $charged;
      $context = ['@order' => $order->id(), '@sku' => (string) $variation->getSku()];
      if ($lookup->status === LookupStatus::Found && $lookup->price !== NULL && $charged !== NULL && $recorded !== NULL) {
        if ($lookup->price->getCurrencyCode() === $recorded->getCurrencyCode() && $lookup->price->equals($recorded)) {
          $counts['validated']++;
          $record['fetched'] = $now;
        }
        else {
          $counts['changed']++;
          $record['provider_amount_at_placement'] = $lookup->price->getNumber();
          $this->logger->warning('Order @order was placed at @charged for SKU @sku, but its live price has changed since it was added (now @live). The order keeps the price shown to the customer; review it.', $context + [
            '@charged' => $charged->getNumber() . ' ' . $charged->getCurrencyCode(),
            '@live' => $lookup->price->getNumber() . ' ' . $lookup->price->getCurrencyCode(),
          ]);
        }
      }
      else {
        $counts['unchecked']++;
        $record['validation'] = 'unchecked';
        $this->logger->warning('The price of SKU @sku on order @order could not be validated with the live provider at placement; it was placed at the price last confirmed. Review it.', $context);
      }
      $order_item->setData(LivePriceManager::ORDER_ITEM_DATA_KEY, $record);
      $order_item->save();
    }
    return $counts;
  }

}
