<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Unit;

use Drupal\remote_data_cache\Http\IpClassifier;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests telling public addresses from private and special ones.
 */
#[CoversClass(IpClassifier::class)]
#[Group('commerce_live_data')]
final class IpClassifierTest extends UnitTestCase {

  /**
   * Tests the classification.
   */
  #[DataProvider('addressProvider')]
  public function testIsPublic(string $address, bool $public): void {
    $this->assertSame($public, IpClassifier::isPublic($address), $address);
  }

  /**
   * Provides addresses and whether they are public.
   *
   * @return array<string, array{0: string, 1: bool}>
   *   The cases.
   */
  public static function addressProvider(): array {
    return [
      'public v4' => ['11.22.33.44', TRUE],
      'public v4 edge of 172.16/12' => ['172.32.0.1', TRUE],
      'public v6' => ['2a00:1450:4001::1', TRUE],
      'this network' => ['0.0.0.0', FALSE],
      'private 10/8' => ['10.1.2.3', FALSE],
      'carrier-grade nat' => ['100.64.0.1', FALSE],
      'loopback' => ['127.0.0.1', FALSE],
      'loopback range' => ['127.255.255.254', FALSE],
      'link-local (cloud metadata)' => ['169.254.169.254', FALSE],
      'private 172.16/12' => ['172.31.255.255', FALSE],
      'private 192.168/16' => ['192.168.1.1', FALSE],
      'documentation' => ['192.0.2.1', FALSE],
      'benchmarking' => ['198.18.0.1', FALSE],
      'multicast' => ['224.0.0.1', FALSE],
      'broadcast' => ['255.255.255.255', FALSE],
      'v6 loopback' => ['::1', FALSE],
      'v6 unspecified' => ['::', FALSE],
      'v4-mapped loopback' => ['::ffff:127.0.0.1', FALSE],
      'v4-mapped private' => ['::ffff:10.0.0.1', FALSE],
      'nat64' => ['64:ff9b::a00:1', FALSE],
      'unique local' => ['fd12:3456::1', FALSE],
      'v6 link-local' => ['fe80::1', FALSE],
      'v6 documentation' => ['2001:db8::1', FALSE],
      '6to4' => ['2002:7f00:1::1', FALSE],
      'v6 multicast' => ['ff02::1', FALSE],
      'not an address' => ['example.test', FALSE],
      'empty' => ['', FALSE],
    ];
  }

}
