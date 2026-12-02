<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce\Context;
use Drupal\commerce_live_data\Event\CustomerKeyEvent;
use Drupal\commerce_live_data\Event\LiveDataEvents;
use Drupal\commerce_live_data\Render\FragmentBuilder;
use Drupal\commerce_live_data\Render\FragmentToken;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Core\Session\AccountInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a fragment shows the organization's price (Commerce 4).
 *
 * On Commerce 4 a customer buys for an organization, and a CUSTOMER_KEY
 * subscriber may price the organization's ERP account. The price shown must
 * be that account's, the same one the cart charges, not the user's own.
 */
#[CoversClass(FragmentBuilder::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class OrganizationPricingTest extends LiveDataKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = ['system'];

  /**
   * The Commerce 4 organization interface; Commerce 3 has none.
   */
  protected const string ORGANIZATION_INTERFACE = 'Drupal\\commerce\\OrganizationInterface';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!interface_exists(self::ORGANIZATION_INTERFACE)) {
      $this->markTestSkipped('Organizations exist from Commerce 4.');
    }
    $this->installConfig(['system']);
  }

  /**
   * Tests the price fragment of a customer buying for an organization.
   */
  public function testFragmentShowsTheOrganizationPrice(): void {
    $customer = $this->createCustomer('olga');
    $variation = $this->createVariation('OG-1', '25.00');
    $this->createPriceProvider([
      ['OG-1', '18.00', (string) $customer->id()],
      ['OG-1', '15.00', 'ORG-7'],
    ]);
    $interface = self::ORGANIZATION_INTERFACE;
    assert(interface_exists($interface));
    $organization = $this->createStub($interface);
    $organization->method('id')->willReturn('7');
    $account = $this->container->get('current_user');
    assert($account instanceof AccountInterface);
    // Commerce 4's current context, buying for the organization. Built by
    // reflection: Commerce 3's Context takes no organization argument.
    $this->container->set('commerce_store.current_context', new class($account, $this->store, $organization) {

      /**
       * Constructs the stand-in current context.
       */
      public function __construct(
        protected AccountInterface $account,
        protected StoreInterface $store,
        protected object $organization,
      ) {}

      /**
       * Returns a context buying for the organization.
       *
       * @param \Drupal\commerce_store\Entity\StoreInterface|null $store
       *   The store.
       * @param array<string, mixed> $data
       *   The context data.
       */
      public function getContext(?StoreInterface $store = NULL, array $data = []): Context {
        $context = (new \ReflectionClass(Context::class))->newInstanceArgs([
          $this->account,
          $store ?? $this->store,
          NULL,
          $data,
          $this->organization,
        ]);
        assert($context instanceof Context);
        return $context;
      }

    });
    $this->container->get('event_dispatcher')->addListener(LiveDataEvents::CUSTOMER_KEY, static function (CustomerKeyEvent $event): void {
      if ($event->organization !== NULL) {
        $event->setCustomerKey('ORG-' . $event->organization->id());
      }
    });

    $build = $this->container->get('commerce_live_data.fragment_builder')->build($variation, FragmentToken::price((int) $variation->id(), FALSE, 'symbol', FALSE), $customer, $this->store);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('$15.00', $html, 'The organization is priced.');
    $this->assertStringNotContainsString('$18.00', $html);
    $this->assertSame('15', $build['#live_data']['amount']);
  }

}
