<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\OrderProcessor;

use Drupal\commerce_live_data\LiveAvailabilityManager;
use Drupal\commerce_live_data\LivePriceManager;
use Drupal\commerce_live_data\LookupPurpose;
use Drupal\commerce_live_data\OrganizationResolver;
use Drupal\commerce_live_data\ProviderRepository;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\OrderPreprocessorInterface;
use Drupal\commerce_price\Calculator;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductVariationInterface;

/**
 * Fetches every live price and stock figure a refresh needs in one call each.
 *
 * Runs before Commerce resolves each item's price. The fresh answers are
 * pinned for the duration of the refresh, so the resolver reads them instead
 * of calling the provider once per item, and LivePriceRecorder unpins them.
 * For the "keep last" policy it registers each item's last live price, and
 * each item's current price in case it has to be held to keep the order in
 * one currency. Enforced stock is fetched fresh too, for the availability
 * check that follows.
 */
final class LivePricePreprocessor implements OrderPreprocessorInterface {

  /**
   * Constructs a new LivePricePreprocessor.
   */
  public function __construct(
    protected LivePriceManager $prices,
    protected LiveAvailabilityManager $availability,
    protected ProviderRepository $providers,
    protected OrganizationResolver $organizations,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function preprocess(OrderInterface $order): void {
    $store = $order->getStore();
    if ($store === NULL) {
      return;
    }
    $customer = $order->getCustomer();
    $organization = $this->organizations->fromOrder($order);
    $items = [];
    $stock = [];
    foreach ($order->getItems() as $order_item) {
      $variation = $order_item->getPurchasedEntity();
      if (!$variation instanceof ProductVariationInterface) {
        continue;
      }
      if ($this->providers->getAvailabilityProvider($variation)?->enforcesAvailability()) {
        $stock[] = [$variation, $customer, $store, $organization];
      }
      if ($order_item->isUnitPriceOverridden()) {
        continue;
      }
      $quantity = (string) $order_item->getQuantity();
      $cid = $this->prices->getLookupId($variation, $quantity, $customer, $store, $organization);
      if ($cid !== NULL) {
        $this->registerPrices($cid, $order_item->getData(LivePriceManager::ORDER_ITEM_DATA_KEY), $order_item->getUnitPrice(), $quantity);
      }
      $items[] = [$variation, $quantity, $customer, $store, $organization];
    }
    if ($items !== []) {
      $this->prices->prefetch($items, LookupPurpose::Transaction, TRUE);
    }
    if ($stock !== []) {
      $this->availability->prefetch($stock, LookupPurpose::Transaction);
    }
  }

  /**
   * Registers an item's last live price and its current price.
   *
   * @param string $cid
   *   The lookup's cache ID.
   * @param mixed $record
   *   The item's price record.
   * @param \Drupal\commerce_price\Price|null $current
   *   The item's current unit price.
   * @param string $quantity
   *   The item's quantity.
   */
  protected function registerPrices(string $cid, mixed $record, ?Price $current, string $quantity): void {
    if ($current !== NULL) {
      $this->prices->registerHeldPrice($cid, $current);
    }
    if (is_array($record) && in_array($record['source'] ?? NULL, ['live', 'kept'], TRUE)
      && isset($record['amount'], $record['currency'], $record['fetched'], $record['quantity'])
      && is_numeric($quantity) && $record['quantity'] === Calculator::trim($quantity)) {
      try {
        $this->prices->registerKeptPrice($cid, new Price((string) $record['amount'], (string) $record['currency']), (int) $record['fetched']);
      }
      catch (\InvalidArgumentException) {
        // A damaged record is simply not kept.
      }
    }
  }

}
