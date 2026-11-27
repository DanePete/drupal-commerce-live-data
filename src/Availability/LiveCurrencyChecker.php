<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Availability;

use Drupal\commerce\Context;
use Drupal\commerce_cart\CartProviderInterface;
use Drupal\commerce_live_data\PriceCurrencyResolver;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_live_data\ProviderRepository;
use Drupal\commerce_order\AvailabilityCheckerInterface;
use Drupal\commerce_order\AvailabilityResult;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_order\Resolver\ChainOrderTypeResolverInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Keeps an order in one currency.
 *
 * On a store that prices customers in other currencies (PRICE_CURRENCY), an
 * item the provider cannot price in the cart's currency would otherwise be
 * priced from the catalog in the store's currency, and Commerce refuses an
 * order whose lines mix currencies with an exception: the cart page fails.
 * Items already in the cart keep their earlier price instead (see
 * LivePriceManager); this refuses a new line that has no price in the
 * cart's currency, with a message, and is neutral everywhere else.
 *
 * The add to cart form checks an item before it belongs to an order, and
 * Commerce adds it to the cart (summing the totals, which throws on mixed
 * currencies) before any refresh. So an item without an order is checked
 * against the cart it is about to join.
 */
final class LiveCurrencyChecker implements AvailabilityCheckerInterface {

  use StringTranslationTrait;

  /**
   * Constructs a new LiveCurrencyChecker.
   */
  public function __construct(
    protected ProviderRepository $providers,
    protected PriceCurrencyResolver $currencies,
    protected ChainOrderTypeResolverInterface $orderTypeResolver,
    protected ?CartProviderInterface $cartProvider = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function applies(OrderItemInterface $order_item): bool {
    return $this->providers->getEnabledProviders(ProviderKind::Price) !== [];
  }

  /**
   * {@inheritdoc}
   */
  public function check(OrderItemInterface $order_item, Context $context): AvailabilityResult {
    $price = $order_item->getUnitPrice();
    $order = $order_item->getOrder() ?? $this->cartFor($order_item, $context);
    if ($price === NULL || $order === NULL) {
      return AvailabilityResult::neutral();
    }
    $others = [];
    foreach ($order->getItems() as $other) {
      $other_price = $other->getUnitPrice();
      if ($other->id() !== $order_item->id() && $other !== $order_item && $other_price !== NULL) {
        $others[] = $other_price->getCurrencyCode();
      }
    }
    if ($others === [] || in_array($price->getCurrencyCode(), $others, TRUE)) {
      return AvailabilityResult::neutral();
    }
    // The cart's currency: the one customers are priced in, if the cart has
    // it, otherwise the most common one.
    $expected = $this->currencies->getCurrencyCode($context->getCustomer(), $context->getStore());
    if (!in_array($expected, $others, TRUE)) {
      $counts = array_count_values($others);
      arsort($counts);
      $expected = (string) array_key_first($counts);
    }
    return AvailabilityResult::unavailable($this->t('%label cannot be priced in @currency right now.', [
      '%label' => (string) $order_item->label(),
      '@currency' => $expected,
    ]), 'commerce_live_data_currency');
  }

  /**
   * Returns the cart a new order item would be added to, if there is one.
   */
  protected function cartFor(OrderItemInterface $order_item, Context $context): ?OrderInterface {
    if ($this->cartProvider === NULL || $order_item->getPurchasedEntity() === NULL) {
      return NULL;
    }
    $order_type = $this->orderTypeResolver->resolve($order_item);
    if ($order_type === NULL) {
      return NULL;
    }
    $cart = $this->cartProvider->getCart($order_type, $context->getStore(), $context->getCustomer());
    return $cart instanceof OrderInterface ? $cart : NULL;
  }

}
