<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache\Http;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * A response sink that refuses to grow past a byte limit.
 *
 * Used as Guzzle's "sink": when a write would cross the limit it writes
 * nothing, which makes curl abort the transfer (a short write is an error to
 * curl), so an oversized or endless response costs at most the limit in
 * memory and stops early instead of running to the timeout.
 */
final class SizeLimitedStream implements StreamInterface {

  use StreamDecoratorTrait;

  /**
   * The decorated stream.
   */
  protected StreamInterface $stream;

  /**
   * Whether a write was refused.
   */
  protected bool $exceeded = FALSE;

  /**
   * Constructs a new SizeLimitedStream.
   *
   * @param int $limit
   *   The most bytes the stream accepts.
   */
  public function __construct(
    protected int $limit,
  ) {
    $resource = fopen('php://temp', 'r+');
    if ($resource === FALSE) {
      throw new \RuntimeException('Cannot open a temporary stream.');
    }
    $this->stream = Utils::streamFor($resource);
  }

  /**
   * {@inheritdoc}
   */
  public function write(string $string): int {
    if ($this->exceeded || ($this->stream->getSize() ?? 0) + strlen($string) > $this->limit) {
      $this->exceeded = TRUE;
      return 0;
    }
    return $this->stream->write($string);
  }

  /**
   * Whether the response was larger than the limit.
   */
  public function exceeded(): bool {
    return $this->exceeded;
  }

}
