<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Checkout;

use Drupal\commerce_live_data\EventSubscriber\OrderPlacementSubscriber;
use Drupal\commerce_live_data\LivePriceManager;
use Drupal\commerce_live_data\ProviderRepository;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_price\Calculator;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Checks live prices before the customer pays.
 *
 * Checkout locks the order on the payment step, and a locked order is never
 * refreshed. So on every checkout step the guard re-prices an order whose
 * live prices are older than their provider's placement window, and stops
 * checkout with a message when that changed a price: the customer sees the
 * new price before paying, not after. A provider can also refuse checkout
 * while any line is not priced live (catalog price, held price), instead of
 * selling at that price.
 */
final class CheckoutGuard {

  use StringTranslationTrait;

  /**
   * Constructs a new CheckoutGuard.
   */
  public function __construct(
    protected ProviderRepository $providers,
    protected TimeInterface $time,
  ) {}

  /**
   * Validates a checkout form submission.
   *
   * A static form callback: forms are serialized into the form cache, so
   * the callback must not hold the service.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function validateForm(array &$form, FormStateInterface $form_state): void {
    $form_object = $form_state->getFormObject();
    $order = is_callable([$form_object, 'getOrder']) ? $form_object->getOrder() : NULL;
    if (!$order instanceof OrderInterface || $order->getState()->getId() !== 'draft') {
      return;
    }
    $guard = \Drupal::service('commerce_live_data.checkout_guard');
    assert($guard instanceof self);
    foreach ($guard->validate($order) as $message) {
      $form_state->setErrorByName('', $message);
    }
  }

  /**
   * Re-prices old live prices and lists what stops checkout.
   *
   * @return list<\Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Messages for the customer; empty when checkout may go ahead.
   */
  public function validate(OrderInterface $order): array {
    $messages = [];
    if ($this->hasOldPrices($order)) {
      $before = $this->unitPrices($order);
      $order->setRefreshState(OrderInterface::REFRESH_ON_SAVE);
      $order->save();
      if ($this->unitPrices($order) !== $before) {
        $messages[] = $this->t('Prices in your cart were updated. Please review your order before you continue.');
      }
    }
    foreach ($order->getItems() as $order_item) {
      $variation = $order_item->getPurchasedEntity();
      $record = $order_item->getData(LivePriceManager::ORDER_ITEM_DATA_KEY);
      if (!$variation instanceof ProductVariationInterface || !is_array($record)
        || !in_array($record['source'] ?? NULL, OrderPlacementSubscriber::NOT_LIVE, TRUE)
        || $record['source'] === 'kept') {
        continue;
      }
      if ($this->providers->getPriceProvider($variation)?->blocksCheckoutWhenNotLive()) {
        $messages[] = $this->notLiveMessage((string) $order_item->label());
      }
    }
    return $messages;
  }

  /**
   * Whether any live price on the order is older than its window.
   */
  protected function hasOldPrices(OrderInterface $order): bool {
    $now = $this->time->getCurrentTime();
    foreach ($order->getItems() as $order_item) {
      $variation = $order_item->getPurchasedEntity();
      $record = $order_item->getData(LivePriceManager::ORDER_ITEM_DATA_KEY);
      if (!$variation instanceof ProductVariationInterface || !is_array($record)) {
        continue;
      }
      $provider = $this->providers->getPriceProvider($variation);
      if ($provider === NULL) {
        continue;
      }
      // A line the provider could not price is asked about again whenever the
      // customer moves on (the circuit breaker bounds the cost), so a provider
      // that has recovered does not leave the customer waiting for the next
      // scheduled refresh. Such a record carries no fetch time.
      $source = $record['source'] ?? NULL;
      if ($provider->blocksCheckoutWhenNotLive() && in_array($source, ['fallback', 'not_found', 'held'], TRUE)) {
        return TRUE;
      }
      if (isset($record['fetched']) && $provider->isPlacementCheckDue((int) $record['fetched'], $now)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Returns the order's unit prices, keyed by order item ID.
   *
   * @return array<int|string, string>
   *   Amount and currency per item.
   */
  protected function unitPrices(OrderInterface $order): array {
    $prices = [];
    foreach ($order->getItems() as $order_item) {
      $price = $order_item->getUnitPrice();
      // Trimmed: the database returns 33.000000 for the 33.00 the provider
      // gave, and the same price must not read as a change.
      $prices[$order_item->id() ?? spl_object_id($order_item)] = $price ? Calculator::trim($price->getNumber()) . ' ' . $price->getCurrencyCode() : '';
    }
    return $prices;
  }

  /**
   * Returns a notice for lines on the catalog price that checkout allows.
   *
   * When the provider fails, a line falls back to the catalog price, which
   * can differ from the customer's own; with refusal off, checkout goes on
   * at that price, and the customer is told before paying rather than left
   * to notice a different total.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   The notice, or NULL when every line is priced live (or refused anyway).
   */
  public function catalogPriceNotice(OrderInterface $order): ?TranslatableMarkup {
    $labels = [];
    foreach ($order->getItems() as $order_item) {
      $variation = $order_item->getPurchasedEntity();
      $record = $order_item->getData(LivePriceManager::ORDER_ITEM_DATA_KEY);
      if ($variation instanceof ProductVariationInterface && is_array($record) && ($record['source'] ?? NULL) === 'fallback'
        && !$this->providers->getPriceProvider($variation)?->blocksCheckoutWhenNotLive()) {
        $labels[] = (string) $order_item->label();
      }
    }
    if ($labels === []) {
      return NULL;
    }
    return $this->formatPlural(count($labels),
      'The price of %labels could not be confirmed just now, so it is shown at the catalog price, which can differ from your usual price. You can complete your order at this price, or come back in a few minutes.',
      'The prices of %labels could not be confirmed just now, so they are shown at the catalog price, which can differ from your usual price. You can complete your order at these prices, or come back in a few minutes.',
      ['%labels' => implode(', ', $labels)],
    );
  }

  /**
   * Returns the message for a line whose price could not be confirmed.
   */
  protected function notLiveMessage(string $label): TranslatableMarkup {
    return $this->t('The price of %label could not be confirmed just now. Please try again in a few minutes.', ['%label' => $label]);
  }

}
