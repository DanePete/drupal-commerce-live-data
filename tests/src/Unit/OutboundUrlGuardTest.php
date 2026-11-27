<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Unit;

use Drupal\remote_data_cache\Exception\OutboundUrlException;
use Drupal\remote_data_cache\Http\OutboundUrlGuard;
use Drupal\Tests\commerce_live_data\StaticHostResolver;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the SSRF guard on provider endpoints.
 */
#[CoversClass(OutboundUrlGuard::class)]
#[Group('commerce_live_data')]
final class OutboundUrlGuardTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    StaticHostResolver::$hosts = [
      'erp.example.test' => ['11.22.33.44'],
      'v6.example.test' => ['2a00:1450:4001::1'],
      'internal.example.test' => ['10.0.0.9'],
      'rebind.example.test' => ['11.22.33.44', '169.254.169.254'],
      'pair.example.test' => ['11.22.33.44', '2a00:1450:4001::1'],
    ];
  }

  /**
   * Tests accepted URLs and the address pinned for each.
   */
  public function testAccepted(): void {
    $guard = new OutboundUrlGuard(new StaticHostResolver());
    $target = $guard->check('https://erp.example.test/v1/prices?x=1');
    $this->assertSame('erp.example.test', $target->host);
    $this->assertSame(443, $target->port);
    $this->assertSame('erp.example.test:443:11.22.33.44', $target->curlResolveEntry());
    $this->assertFalse($target->isIpLiteral);

    $this->assertSame('v6.example.test:8443:[2a00:1450:4001::1]', $guard->check('https://V6.Example.Test:8443/')->curlResolveEntry());
    $this->assertTrue($guard->check('https://11.22.33.44/prices')->isIpLiteral);
    $this->assertSame('10.0.0.9', $guard->check('https://internal.example.test/', TRUE)->address);
    $this->assertSame(80, $guard->check('http://erp.example.test/', FALSE, TRUE)->port);
    // Every checked address is pinned, so curl keeps its failover.
    $this->assertSame('pair.example.test:443:11.22.33.44,[2a00:1450:4001::1]', $guard->check('https://pair.example.test/')->curlResolveEntry());
  }

  /**
   * Tests refused URLs.
   */
  #[DataProvider('refusedProvider')]
  public function testRefused(string $url, bool $allow_private, bool $allow_http, string $message): void {
    $guard = new OutboundUrlGuard(new StaticHostResolver());
    $this->expectException(OutboundUrlException::class);
    $this->expectExceptionMessage($message);
    $guard->check($url, $allow_private, $allow_http);
  }

  /**
   * Provides refused URLs.
   *
   * @return array<string, array{0: string, 1: bool, 2: bool, 3: string}>
   *   The cases: URL, allow private, allow http, expected message part.
   */
  public static function refusedProvider(): array {
    return [
      'empty' => ['', FALSE, FALSE, 'empty'],
      'relative' => ['/prices', FALSE, FALSE, 'not an absolute URL'],
      'whitespace' => ["https://erp.example.test/\nHost: evil", FALSE, FALSE, 'whitespace'],
      'http by default' => ['http://erp.example.test/', FALSE, FALSE, 'must use https'],
      'other scheme' => ['ftp://erp.example.test/', FALSE, TRUE, 'https or http'],
      'file scheme' => ['file:///etc/passwd', FALSE, TRUE, 'not an absolute URL'],
      'gopher' => ['gopher://erp.example.test/', FALSE, FALSE, 'must use https'],
      'credentials' => ['https://user:pass@erp.example.test/', FALSE, FALSE, 'must not contain credentials'],
      'private name' => ['https://internal.example.test/', FALSE, FALSE, 'private'],
      'loopback literal' => ['https://127.0.0.1/', FALSE, FALSE, 'private'],
      'metadata literal' => ['https://169.254.169.254/latest/meta-data/', FALSE, FALSE, 'private'],
      'v6 loopback literal' => ['https://[::1]/', FALSE, FALSE, 'private'],
      'mapped v4 literal' => ['https://[::ffff:127.0.0.1]/', FALSE, FALSE, 'private'],
      'one bad address of several' => ['https://rebind.example.test/', FALSE, FALSE, 'private'],
      'does not resolve' => ['https://nowhere.example.test/', FALSE, FALSE, 'does not resolve'],
      'port zero' => ['https://erp.example.test:0/', FALSE, FALSE, 'invalid port'],
    ];
  }

  /**
   * Tests that an unresolvable host is marked so forms can warn instead.
   */
  public function testUnresolvableCode(): void {
    try {
      (new OutboundUrlGuard(new StaticHostResolver()))->check('https://nowhere.example.test/');
      $this->fail('Expected an exception.');
    }
    catch (OutboundUrlException $e) {
      $this->assertSame(OutboundUrlException::UNRESOLVABLE, $e->getCode());
    }
  }

}
