<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Functional;

use Drupal\commerce_live_data\Entity\Location;
use Drupal\Core\Url;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests access to every route the module defines.
 */
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class RouteAccessTest extends LiveDataBrowserTestBase {

  /**
   * Tests anonymous, status-only and administrative access.
   */
  public function testRouteAccess(): void {
    $price = $this->createFakePriceProvider([]);
    $stock = $this->createFakeAvailabilityProvider([]);
    $location = Location::load('north');
    $this->assertNotNull($location);
    $this->drupalLogout();

    $admin_urls = [
      Url::fromRoute('commerce_live_data.settings'),
      Url::fromRoute('entity.commerce_live_price_provider.collection'),
      Url::fromRoute('entity.commerce_live_price_provider.add_form'),
      $price->toUrl('edit-form'),
      $price->toUrl('delete-form'),
      $price->toUrl('reset-circuit-form'),
      $price->toUrl('test-form'),
      Url::fromRoute('entity.commerce_live_stock_provider.collection'),
      Url::fromRoute('entity.commerce_live_stock_provider.add_form'),
      $stock->toUrl('edit-form'),
      $stock->toUrl('delete-form'),
      $stock->toUrl('reset-circuit-form'),
      $stock->toUrl('test-form'),
      Url::fromRoute('entity.commerce_live_data_location.collection'),
      Url::fromRoute('entity.commerce_live_data_location.add_form'),
      $location->toUrl('edit-form'),
      $location->toUrl('delete-form'),
    ];
    $status_url = Url::fromRoute('commerce_live_data.status');

    // Anonymous visitors are denied everything administrative.
    foreach (array_merge($admin_urls, [$status_url]) as $url) {
      $this->drupalGet($url);
      $this->assertSession()->statusCodeEquals(403);
    }

    // The status permission opens only the status page.
    $this->drupalLogin($this->drupalCreateUser(['view commerce live data status']));
    $this->drupalGet($status_url);
    $this->assertSession()->statusCodeEquals(200);
    foreach ($admin_urls as $url) {
      $this->drupalGet($url);
      $this->assertSession()->statusCodeEquals(403);
    }
    // A status viewer sees no administrative operations.
    $this->drupalGet($status_url);
    $this->assertSession()->linkNotExists('Reset circuit');
    $this->assertSession()->linkNotExists('Change the settings');

    // Administrators reach everything.
    $this->drupalLogin($this->drupalCreateUser(['administer commerce live data', 'access administration pages']));
    foreach (array_merge($admin_urls, [$status_url]) as $url) {
      $this->drupalGet($url);
      $this->assertSession()->statusCodeEquals(200);
    }
  }

  /**
   * Tests that the storefront endpoints need the product view permission.
   */
  public function testStorefrontEndpoints(): void {
    $urls = [
      Url::fromRoute('commerce_live_data.fragments', [], ['query' => ['items' => '1.p0s1']]),
      Url::fromRoute('commerce_live_data.data', [], ['query' => ['items' => '1']]),
    ];
    $this->drupalLogout();
    Role::load(RoleInterface::ANONYMOUS_ID)?->revokePermission('view commerce_product')->save();
    foreach ($urls as $url) {
      $this->drupalGet($url);
      $this->assertSession()->statusCodeEquals(403);
    }
    Role::load(RoleInterface::ANONYMOUS_ID)?->grantPermission('view commerce_product')->save();
    foreach ($urls as $url) {
      $this->drupalGet($url);
      $this->assertSession()->statusCodeEquals(200);
    }
  }

  /**
   * Tests that the administrative permission is marked as restricted.
   */
  public function testPermissionIsRestricted(): void {
    $permissions = $this->container->get('user.permissions')->getPermissions();
    $this->assertTrue($permissions['administer commerce live data']['restrict access']);
    $this->assertArrayNotHasKey('restrict access', $permissions['view commerce live data status']);
  }

}
