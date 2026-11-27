<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Unit;

use Drupal\Component\Datetime\Time;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\remote_data_cache\Http\HostResolver;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that name resolution is cached, failures included.
 *
 * The system resolver blocks for its own timeout, which PHP cannot bound.
 * During a DNS outage a remembered failure costs one stall per interval
 * instead of one per call.
 */
#[CoversClass(HostResolver::class)]
#[Group('commerce_live_data')]
final class HostResolverTest extends UnitTestCase {

  /**
   * Tests that a failure is remembered and a success keeps only addresses.
   */
  public function testFailuresAreRemembered(): void {
    $time = new Time();
    $resolver = new class(new MemoryBackend($time), $time) extends HostResolver {

      /**
       * How often the system resolver was asked.
       */
      public int $lookups = 0;

      /**
       * What the system resolver answers, keyed by host.
       *
       * @var array<string, string[]>
       */
      public array $answers = [];

      /**
       * {@inheritdoc}
       */
      protected function lookup(string $host): array {
        $this->lookups++;
        return $this->answers[$host] ?? [];
      }

    };
    $this->assertSame([], $resolver->resolve('down.example.test'));
    $this->assertSame([], $resolver->resolve('down.example.test'));
    $this->assertSame(1, $resolver->lookups, 'The failure was remembered.');

    $resolver->answers['up.example.test'] = ['203.0.113.10', 'not-an-address', '203.0.113.10', '2001:db8::10'];
    $this->assertSame(['203.0.113.10', '2001:db8::10'], $resolver->resolve('up.example.test'));
    $resolver->resolve('up.example.test');
    $this->assertSame(2, $resolver->lookups);
  }

}
