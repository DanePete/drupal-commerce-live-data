<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Entity;

use Drupal\commerce_live_data\Plugin\Commerce\LivePriceProvider\LivePriceProviderInterface;

/**
 * A configured live price provider.
 */
interface PriceProviderInterface extends ProviderInterface {

  /**
   * On a transaction failure, price the item from Drupal's own price.
   */
  public const string POLICY_FALLBACK = 'fallback';

  /**
   * On a transaction failure, keep the item's last live price if recent.
   */
  public const string POLICY_KEEP_LAST = 'keep_last';

  /**
   * {@inheritdoc}
   */
  public function getPlugin(): LivePriceProviderInterface;

  /**
   * Returns what happens when the provider fails while pricing an order.
   *
   * @return string
   *   One of the POLICY_* constants.
   */
  public function getTransactionFailurePolicy(): string;

  /**
   * Returns how old a kept live price may be, in seconds.
   *
   * Applies to the "keep last" policy only.
   */
  public function getKeepLastMaxAge(): int;

  /**
   * Returns how long a transaction price may be reused, in seconds.
   *
   * Commerce prices the same item several times while adding it to a cart
   * (form validation, submission, the cart save). Within this window, and
   * within one PHP process only, the first fresh answer is reused. The
   * display cache is never used for transactions.
   */
  public function getTransactionReuseWindow(): int;

  /**
   * Sets the transaction policy.
   */
  public function setTransactionPolicy(string $failure_policy, int $keep_last_max_age, int $reuse_window): static;

  /**
   * Returns the oldest live price placed without checking it again.
   *
   * In seconds. An order locked for payment is not refreshed, so at
   * placement any line priced longer ago than this is asked again.
   */
  public function getPlacementMaxAge(): int;

  /**
   * Sets the oldest live price placed without checking it again.
   */
  public function setPlacementMaxAge(int $seconds): static;

  /**
   * Whether a live price must be asked again before payment or at placement.
   *
   * A maximum age of zero means every time, including for a price fetched
   * in the same second.
   *
   * @param int $fetched
   *   When the price was fetched, as a Unix timestamp.
   * @param int $now
   *   The current time, as a Unix timestamp.
   */
  public function isPlacementCheckDue(int $fetched, int $now): bool;

  /**
   * Whether checkout is refused while a line is not priced live.
   *
   * A line on the catalog price (provider failed or had no price) or held at
   * an earlier price stops checkout with a message, instead of being sold
   * at that price.
   */
  public function blocksCheckoutWhenNotLive(): bool;

  /**
   * Sets whether checkout is refused while a line is not priced live.
   */
  public function setBlocksCheckoutWhenNotLive(bool $block): static;

  /**
   * Whether a zero price is a real price.
   *
   * Many ERPs answer 0 for "no contract price" or "call for price", so by
   * default a zero is treated as no price.
   */
  public function allowsZeroPrice(): bool;

  /**
   * Sets whether a zero price is a real price.
   */
  public function setAllowZeroPrice(bool $allow): static;

  /**
   * Whether answers are rounded to their currency's precision.
   */
  public function roundsPrices(): bool;

  /**
   * Sets whether answers are rounded to their currency's precision.
   */
  public function setRoundPrices(bool $round): static;

}
