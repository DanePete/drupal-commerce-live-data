<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache\Http;

/**
 * An outbound URL the SSRF guard has approved, with the address to use.
 */
final class OutboundTarget {

  /**
   * Constructs a new OutboundTarget.
   *
   * @param string $url
   *   The URL.
   * @param string $scheme
   *   The scheme: "https" or "http".
   * @param string $host
   *   The host, lowercased, without IPv6 brackets.
   * @param int $port
   *   The port.
   * @param string $address
   *   The first checked IP address.
   * @param bool $isIpLiteral
   *   Whether the URL names an IP address rather than a host name.
   * @param list<string> $addresses
   *   Every checked address; the connection may use any of them.
   */
  public function __construct(
    public readonly string $url,
    public readonly string $scheme,
    public readonly string $host,
    public readonly int $port,
    public readonly string $address,
    public readonly bool $isIpLiteral,
    public readonly array $addresses = [],
  ) {}

  /**
   * Returns the CURLOPT_RESOLVE entry that pins the checked address.
   *
   * Without it curl would resolve the name again, and a DNS answer that
   * changed in between (DNS rebinding) could reach an internal address.
   */
  public function curlResolveEntry(): string {
    // Every checked address, so curl can still fail over between them.
    $addresses = array_map(
      static fn (string $address): string => str_contains($address, ':') ? '[' . $address . ']' : $address,
      $this->addresses !== [] ? $this->addresses : [$this->address],
    );
    return $this->host . ':' . $this->port . ':' . implode(',', $addresses);
  }

}
