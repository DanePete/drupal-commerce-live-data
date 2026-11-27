<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce_live_data\Cache\Context\CustomerCacheContext;
use Drupal\commerce_live_data\CustomerKeyResolver;
use Drupal\commerce_live_data\Event\CustomerKeyEvent;
use Drupal\commerce_live_data\Event\LiveDataEvents;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests customer key sources, the event and the customer cache context.
 */
#[CoversClass(CustomerKeyResolver::class)]
#[CoversClass(CustomerCacheContext::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class CustomerKeyTest extends LiveDataKernelTestBase {

  /**
   * Tests the user ID, a user field, and the anonymous key.
   */
  public function testSources(): void {
    $keys = $this->container->get('commerce_live_data.customer_key_resolver');
    $user = $this->createCustomer('jo');
    $this->assertSame((string) $user->id(), $keys->getCustomerKey($user, $this->store));
    $this->assertNull($keys->getCustomerKey(new AnonymousUserSession(), $this->store));

    FieldStorageConfig::create([
      'field_name' => 'field_account_number',
      'entity_type' => 'user',
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_account_number',
      'entity_type' => 'user',
      'bundle' => 'user',
      'label' => 'Account number',
    ])->save();
    $this->config('commerce_live_data.settings')
      ->set('customer_key.source', 'field')
      ->set('customer_key.field', 'field_account_number')
      ->set('anonymous.customer_key', ' WEB ')
      ->save();
    $with_number = $this->createUser([], 'kim', FALSE, ['field_account_number' => ' NW-7781 ']);
    $without_number = $this->createCustomer('lou');
    $keys->reset();
    $this->assertSame('NW-7781', $keys->getCustomerKey($with_number, $this->store));
    $this->assertNull($keys->getCustomerKey($without_number, $this->store), 'An empty field means no key.');
    $this->assertSame('WEB', $keys->getCustomerKey(new AnonymousUserSession(), $this->store));
  }

  /**
   * Tests that the event decides the key.
   */
  public function testEvent(): void {
    $user = $this->createCustomer('max');
    $this->container->get('event_dispatcher')->addListener(LiveDataEvents::CUSTOMER_KEY, static function (CustomerKeyEvent $event): void {
      // Every employee of the organization is priced under its account.
      $event->setCustomerKey('ORG-' . $event->account->getAccountName());
    });
    $this->assertSame('ORG-max', $this->container->get('commerce_live_data.customer_key_resolver')->getCustomerKey($user, $this->store));
  }

  /**
   * Tests that the organization being priced for reaches the event.
   *
   * On Commerce 4 one user can buy for several organizations and switch
   * between them mid-request, so the key, and its memo, follow the
   * organization. Any entity stands in for one here.
   */
  public function testOrganization(): void {
    $user = $this->createCustomer('nina');
    $first = $this->createCustomer('org_first');
    $second = $this->createCustomer('org_second');
    $this->container->get('event_dispatcher')->addListener(LiveDataEvents::CUSTOMER_KEY, static function (CustomerKeyEvent $event): void {
      if ($event->organization !== NULL) {
        $event->setCustomerKey('ORG-' . $event->organization->id());
      }
    });
    $keys = $this->container->get('commerce_live_data.customer_key_resolver');
    $this->assertSame('ORG-' . $first->id(), $keys->getCustomerKey($user, $this->store, $first));
    $this->assertSame('ORG-' . $second->id(), $keys->getCustomerKey($user, $this->store, $second));
    $this->assertSame((string) $user->id(), $keys->getCustomerKey($user, $this->store));
  }

  /**
   * Tests the cache context value: hashed, shared per key, distinct per key.
   */
  public function testCacheContext(): void {
    $this->container->get('event_dispatcher')->addListener(LiveDataEvents::CUSTOMER_KEY, static function (CustomerKeyEvent $event): void {
      $event->setCustomerKey(str_starts_with($event->account->getAccountName(), 'acme') ? 'ACME' : $event->getCustomerKey());
    });
    $current_user = $this->container->get('current_user');
    $keys = $this->container->get('commerce_live_data.customer_key_resolver');
    $context = $this->container->get('cache_context.commerce_live_data_customer');

    $current_user->setAccount($this->createCustomer('acme_buyer'));
    $first = $context->getContext();
    $current_user->setAccount($this->createCustomer('acme_approver'));
    $keys->reset();
    $second = $context->getContext();
    $current_user->setAccount($this->createCustomer('northwind_buyer'));
    $keys->reset();
    $third = $context->getContext();

    $this->assertSame($first, $second, 'Two users of the same account share cached fragments.');
    $this->assertNotSame($first, $third);
    $this->assertStringNotContainsString('ACME', $first);
    $current_user->setAccount(new AnonymousUserSession());
    $keys->reset();
    $this->assertSame('none', $context->getContext());
  }

}
