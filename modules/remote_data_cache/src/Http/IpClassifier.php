<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache\Http;

/**
 * Tells public internet addresses from private, reserved and special ones.
 *
 * PHP's FILTER_FLAG_NO_PRIV_RANGE and FILTER_FLAG_NO_RES_RANGE have changed
 * meaning between PHP versions and miss ranges such as carrier-grade NAT and
 * IPv4-mapped IPv6, so the ranges are listed here explicitly (RFC 6890 and
 * the IANA special-purpose registries).
 */
final class IpClassifier {

  /**
   * IPv4 ranges that are not public unicast addresses.
   */
  protected const array IPV4_NON_PUBLIC = [
    '0.0.0.0/8',
    '10.0.0.0/8',
    '100.64.0.0/10',
    '127.0.0.0/8',
    '169.254.0.0/16',
    '172.16.0.0/12',
    '192.0.0.0/24',
    '192.0.2.0/24',
    '192.88.99.0/24',
    '192.168.0.0/16',
    '198.18.0.0/15',
    '198.51.100.0/24',
    '203.0.113.0/24',
    '224.0.0.0/4',
    '240.0.0.0/4',
  ];

  /**
   * IPv6 ranges that are not public unicast addresses.
   */
  protected const array IPV6_NON_PUBLIC = [
    '::/96',
    '::ffff:0:0/96',
    '64:ff9b::/96',
    '64:ff9b:1::/48',
    '100::/64',
    '2001::/23',
    '2001:db8::/32',
    '2002::/16',
    'fc00::/7',
    'fe80::/10',
    'fec0::/10',
    'ff00::/8',
  ];

  /**
   * Whether an address is a valid IP address of any kind.
   */
  public static function isIp(string $address): bool {
    return filter_var($address, FILTER_VALIDATE_IP) !== FALSE;
  }

  /**
   * Whether an address is a public unicast address.
   *
   * Invalid input is never public.
   */
  public static function isPublic(string $address): bool {
    $packed = @inet_pton($address);
    if ($packed === FALSE) {
      return FALSE;
    }
    $ranges = strlen($packed) === 4 ? self::IPV4_NON_PUBLIC : self::IPV6_NON_PUBLIC;
    foreach ($ranges as $cidr) {
      if (self::inRange($packed, $cidr)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Whether a packed address lies inside a CIDR range of the same family.
   */
  protected static function inRange(string $packed, string $cidr): bool {
    [$network, $bits] = explode('/', $cidr);
    $packed_network = inet_pton($network);
    if ($packed_network === FALSE || strlen($packed_network) !== strlen($packed)) {
      return FALSE;
    }
    $bits = (int) $bits;
    $bytes = intdiv($bits, 8);
    if (substr($packed, 0, $bytes) !== substr($packed_network, 0, $bytes)) {
      return FALSE;
    }
    $remainder = $bits % 8;
    if ($remainder === 0) {
      return TRUE;
    }
    $mask = (0xFF << (8 - $remainder)) & 0xFF;
    return (ord($packed[$bytes]) & $mask) === (ord($packed_network[$bytes]) & $mask);
  }

}
