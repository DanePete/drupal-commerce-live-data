<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Limits how often one visitor may call the storefront endpoints.
 *
 * Each request can cost provider calls, and the fragment and JSON endpoints
 * are open to anyone who may view products. The limit is per user for
 * signed-in visitors (many buyers can share an office address) and per IP
 * address for anonymous ones.
 */
final class EndpointFlood {

  /**
   * The flood event name.
   */
  public const string EVENT = 'commerce_live_data.endpoint';

  /**
   * The flood window, in seconds.
   */
  protected const int WINDOW = 60;

  /**
   * Constructs a new EndpointFlood.
   */
  public function __construct(
    protected FloodInterface $flood,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Registers a request, refusing it when over the limit.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException
   *   When the visitor is over the limit.
   */
  public function register(Request $request, AccountInterface $account): void {
    $limit = (int) ($this->configFactory->get('commerce_live_data.settings')->get('fragments.flood_limit') ?? 600);
    if ($limit <= 0) {
      return;
    }
    $identifier = $account->isAuthenticated() ? 'uid:' . $account->id() : 'ip:' . $request->getClientIp();
    if (!$this->flood->isAllowed(self::EVENT, $limit, self::WINDOW, $identifier)) {
      throw new TooManyRequestsHttpException(self::WINDOW, 'Too many live data requests.');
    }
    $this->flood->register(self::EVENT, self::WINDOW, $identifier);
  }

}
