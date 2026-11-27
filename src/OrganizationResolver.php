<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data;

use Drupal\commerce\Context;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Entity\EntityInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Finds the organization a customer buys for, on Commerce 4.
 *
 * Commerce 4 prices for an organization (a company account) rather than a
 * user. Commerce 3 has no organizations, and every method here returns NULL
 * there, so the same code runs on both.
 */
final class OrganizationResolver {

  /**
   * Constructs a new OrganizationResolver.
   */
  public function __construct(
    #[Autowire(service: 'service_container')]
    protected ContainerInterface $container,
  ) {}

  /**
   * Returns the organization of the current visitor, if any.
   */
  public function current(): ?EntityInterface {
    if (!$this->container->has('commerce_store.current_context')) {
      return NULL;
    }
    $current_context = $this->container->get('commerce_store.current_context');
    $context = is_object($current_context) && is_callable([$current_context, 'getContext']) ? $current_context->getContext() : NULL;
    return $context instanceof Context ? $this->fromContext($context) : NULL;
  }

  /**
   * Returns the organization a pricing context is for, if any.
   */
  public function fromContext(Context $context): ?EntityInterface {
    return self::organizationOf($context);
  }

  /**
   * Returns the organization an order belongs to, if any.
   */
  public function fromOrder(OrderInterface $order): ?EntityInterface {
    return self::organizationOf($order);
  }

  /**
   * Calls getOrganization() where it exists (Commerce 4).
   */
  protected static function organizationOf(object $object): ?EntityInterface {
    $callable = [$object, 'getOrganization'];
    if (!is_callable($callable)) {
      return NULL;
    }
    $organization = $callable();
    return $organization instanceof EntityInterface ? $organization : NULL;
  }

}
