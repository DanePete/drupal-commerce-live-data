<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache\Http;

use Drupal\remote_data_cache\Exception\OutboundUrlException;

/**
 * Checks outbound URLs before any connection is made.
 *
 * The endpoint comes from configuration, which an attacker who gains a
 * configuration-editing role, or a careless config import, can change. So
 * the guard allows https only (http on request), refuses credentials in the
 * URL (they belong in the Key module), refuses private, loopback, link-local
 * and other special addresses unless the caller explicitly allows a
 * private network, and returns the checked address so the connection is
 * pinned to it.
 */
class OutboundUrlGuard {

  /**
   * Constructs a new OutboundUrlGuard.
   */
  public function __construct(
    protected HostResolverInterface $resolver,
  ) {}

  /**
   * Checks a URL.
   *
   * @param string $url
   *   The URL.
   * @param bool $allow_private_network
   *   Whether non-public addresses are allowed (an ERP on a VPN, say).
   * @param bool $allow_http
   *   Whether plain http is allowed.
   *
   * @throws \Drupal\remote_data_cache\Exception\OutboundUrlException
   *   When the URL is refused. The message is log-safe.
   */
  public function check(string $url, bool $allow_private_network = FALSE, bool $allow_http = FALSE): OutboundTarget {
    if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7F]/', $url)) {
      throw new OutboundUrlException('The endpoint URL is empty, too long or contains whitespace or control characters.');
    }
    $parts = parse_url($url);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
      throw new OutboundUrlException('The endpoint URL is not an absolute URL.');
    }
    $scheme = strtolower($parts['scheme']);
    $allowed_schemes = $allow_http ? ['https', 'http'] : ['https'];
    if (!in_array($scheme, $allowed_schemes, TRUE)) {
      throw new OutboundUrlException($allow_http ? 'The endpoint URL must use https or http.' : 'The endpoint URL must use https.');
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
      throw new OutboundUrlException('The endpoint URL must not contain credentials; store them in a key.');
    }
    $host = strtolower(trim($parts['host'], '[]'));
    if ($host === '') {
      throw new OutboundUrlException('The endpoint URL has no host.');
    }
    $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
    if ($port < 1 || $port > 65535) {
      throw new OutboundUrlException('The endpoint URL has an invalid port.');
    }

    $is_literal = IpClassifier::isIp($host);
    $addresses = $is_literal ? [$host] : $this->resolver->resolve($host);
    if ($addresses === []) {
      throw new OutboundUrlException('The endpoint host name does not resolve.', OutboundUrlException::UNRESOLVABLE);
    }
    if (!$allow_private_network) {
      foreach ($addresses as $address) {
        // One bad address refuses the host: a name that resolves to both a
        // public and an internal address must not be usable to reach the
        // internal one.
        if (!IpClassifier::isPublic($address)) {
          throw new OutboundUrlException('The endpoint resolves to a private, loopback, link-local or reserved address; allow private network addresses if that is intended.');
        }
      }
    }
    return new OutboundTarget($url, $scheme, $host, $port, $addresses[0], $is_literal, array_values($addresses));
  }

}
