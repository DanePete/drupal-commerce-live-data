<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Lookup;

use Drupal\commerce_live_data\LookupSource;
use Drupal\commerce_live_data\LookupStatus;
use Drupal\commerce_live_data\Provider\AvailabilityRequest;
use Drupal\commerce_live_data\Provider\AvailabilityResponse;
use Drupal\remote_data_cache\FailureReason;

/**
 * The result of looking up one item's live availability.
 */
final class AvailabilityLookup {

  use LookupResultTrait;

  /**
   * Constructs a new AvailabilityLookup.
   *
   * @param \Drupal\commerce_live_data\LookupStatus $status
   *   The outcome.
   * @param string|null $providerId
   *   The availability provider config entity ID, when one applied.
   * @param \Drupal\commerce_live_data\Provider\AvailabilityRequest|null $request
   *   The request, when one was built.
   * @param \Drupal\commerce_live_data\Provider\AvailabilityResponse|null $response
   *   The provider's answer, when it answered.
   * @param \Drupal\commerce_live_data\LookupSource $source
   *   Where the data came from.
   * @param \Drupal\remote_data_cache\FailureReason|null $reason
   *   Why there is no live data, for failures and skips.
   * @param int|null $fetchedAt
   *   When the provider produced the data.
   * @param int|null $expiresAt
   *   When cached data stops being valid; NULL when nothing expires.
   * @param string[] $cacheTags
   *   Cache tags that invalidate this result.
   * @param bool $variesByCustomer
   *   Whether the result depends on the customer.
   * @param bool $enforced
   *   Whether the provider blocks purchases above the available quantity.
   */
  public function __construct(
    public readonly LookupStatus $status,
    public readonly ?string $providerId = NULL,
    public readonly ?AvailabilityRequest $request = NULL,
    public readonly ?AvailabilityResponse $response = NULL,
    public readonly LookupSource $source = LookupSource::None,
    public readonly ?FailureReason $reason = NULL,
    public readonly ?int $fetchedAt = NULL,
    public readonly ?int $expiresAt = NULL,
    public readonly array $cacheTags = [],
    public readonly bool $variesByCustomer = FALSE,
    public readonly bool $enforced = FALSE,
  ) {}

  /**
   * Creates a result for an item no live provider covers.
   *
   * @param string|null $providerId
   *   The provider config entity ID, when one applied.
   * @param string[] $cacheTags
   *   Cache tags that would make the answer change.
   * @param bool $variesByCustomer
   *   Whether the answer depends on the customer.
   */
  public static function notApplicable(?string $providerId = NULL, array $cacheTags = [], bool $variesByCustomer = FALSE): self {
    return new self(LookupStatus::NotApplicable, $providerId, cacheTags: $cacheTags, variesByCustomer: $variesByCustomer);
  }

  /**
   * Returns a copy whose data came from the given source.
   */
  public function withSource(LookupSource $source): self {
    return new self($this->status, $this->providerId, $this->request, $this->response, $source, $this->reason, $this->fetchedAt, $this->expiresAt, $this->cacheTags, $this->variesByCustomer, $this->enforced);
  }

}
