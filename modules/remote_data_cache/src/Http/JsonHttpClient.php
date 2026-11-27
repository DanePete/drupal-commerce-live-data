<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache\Http;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Http\ClientFactory;
use Drupal\remote_data_cache\Exception\OutboundUrlException;
use Drupal\remote_data_cache\Exception\RemoteCallException;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;

/**
 * Posts JSON to a remote endpoint with hard limits on time and size.
 *
 * Every limit is enforced here rather than left to Guzzle's defaults, which
 * wait 30 seconds (and vendor SDKs often 120) while a PHP worker sits idle:
 * a short connect timeout, a short total timeout, no redirects, a response
 * size cap, and the connection pinned to the address the SSRF guard checked.
 * Failures become RemoteCallException with log-safe messages: no URL query,
 * request body or response body ever reaches the log.
 */
class JsonHttpClient {

  /**
   * The highest timeout the client accepts, in seconds.
   */
  public const float MAX_TIMEOUT = 10.0;

  /**
   * Constructs a new JsonHttpClient.
   */
  public function __construct(
    protected ClientFactory $clientFactory,
    protected OutboundUrlGuard $urlGuard,
    protected UuidInterface $uuid,
  ) {}

  /**
   * Posts a JSON body and returns the decoded JSON response.
   *
   * @param string $url
   *   The endpoint URL.
   * @param array<string, mixed> $body
   *   The request body.
   * @param array<string, string> $headers
   *   Extra request headers (authentication included).
   * @param array{connect_timeout?: float, timeout?: float, max_bytes?: int, allow_private_network?: bool, allow_http?: bool} $limits
   *   The limits. Timeouts are clamped to MAX_TIMEOUT.
   *
   * @return array<mixed>
   *   The decoded response.
   *
   * @throws \Drupal\remote_data_cache\Exception\RemoteCallException
   *   On any failure.
   */
  public function postJson(string $url, array $body, array $headers, array $limits): array {
    $connect_timeout = min(self::MAX_TIMEOUT, max(0.1, (float) ($limits['connect_timeout'] ?? 1.0)));
    $timeout = min(self::MAX_TIMEOUT, max(0.1, (float) ($limits['timeout'] ?? 2.5)));
    $max_bytes = max(1024, (int) ($limits['max_bytes'] ?? 1048576));

    try {
      $target = $this->urlGuard->check($url, (bool) ($limits['allow_private_network'] ?? FALSE), (bool) ($limits['allow_http'] ?? FALSE));
    }
    catch (OutboundUrlException $e) {
      throw RemoteCallException::configuration($e->getMessage(), $e);
    }

    try {
      $payload = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    catch (\JsonException $e) {
      throw RemoteCallException::configuration('The request body could not be encoded as JSON.', $e);
    }

    $sink = new SizeLimitedStream($max_bytes);
    $options = [
      'connect_timeout' => $connect_timeout,
      'timeout' => $timeout,
      'read_timeout' => $timeout,
      'allow_redirects' => FALSE,
      'http_errors' => FALSE,
      'sink' => $sink,
      'headers' => $headers + [
        'Accept' => 'application/json',
        'Content-Type' => 'application/json',
        'X-Request-Id' => $this->uuid->generate(),
      ],
      'body' => $payload,
      // Refuse a declared oversize body before reading any of it. Typed
      // loosely: some handlers (Guzzle's MockHandler) call it with what was
      // queued, which need not be a response.
      'on_headers' => static function (mixed $response) use ($max_bytes): void {
        if (!$response instanceof ResponseInterface) {
          return;
        }
        $length = $response->getHeaderLine('Content-Length');
        if ($length !== '' && ctype_digit($length) && (int) $length > $max_bytes) {
          throw new \LengthException('Response too large.');
        }
      },
    ];
    if (!$target->isIpLiteral) {
      $options['curl'] = [CURLOPT_RESOLVE => [$target->curlResolveEntry()]];
    }

    try {
      $response = $this->clientFactory->fromOptions()->request('POST', $url, $options);
    }
    catch (GuzzleException $e) {
      // One clause for every transport failure: Guzzle 7 splits them into
      // connect and request exceptions, Guzzle 8 into network, timeout and
      // response exceptions, and what matters here is only what went wrong.
      if ($sink->exceeded() || $e->getPrevious() instanceof \LengthException) {
        throw RemoteCallException::invalidResponse(sprintf('The response was larger than %d bytes.', $max_bytes), $e);
      }
      throw $this->transportException($e, $timeout);
    }

    if ($sink->exceeded()) {
      throw RemoteCallException::invalidResponse(sprintf('The response was larger than %d bytes.', $max_bytes));
    }
    $status = $response->getStatusCode();
    if ($status < 200 || $status >= 300) {
      throw RemoteCallException::httpStatus($status);
    }
    $content_type = strtolower($response->getHeaderLine('Content-Type'));
    if (!str_contains($content_type, 'json')) {
      throw RemoteCallException::invalidResponse('The response is not JSON (unexpected Content-Type).');
    }

    $sink->rewind();
    $contents = $sink->getContents();
    try {
      $decoded = json_decode($contents, TRUE, 64, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $e) {
      throw RemoteCallException::invalidResponse('The response is not valid JSON.', $e);
    }
    if (!is_array($decoded)) {
      throw RemoteCallException::invalidResponse('The response is not a JSON object.');
    }
    return $decoded;
  }

  /**
   * Converts a transport error into a remote call exception.
   */
  protected function transportException(\Throwable $e, float $timeout): RemoteCallException {
    // Guzzle 7 reports the cURL error number in the handler context; Guzzle 8
    // has no such context and says "timeout" with the exception's class.
    $context = method_exists($e, 'getHandlerContext') ? $e->getHandlerContext() : [];
    $errno = is_array($context) && isset($context['errno']) && is_int($context['errno']) ? $context['errno'] : NULL;
    $timed_out = $errno === 28 || str_contains($e::class, 'Timeout') || stripos($e->getMessage(), 'timed out') !== FALSE;
    // 28 is CURLE_OPERATION_TIMEDOUT.
    if ($timed_out) {
      return RemoteCallException::timeout(sprintf('No complete response within %s seconds.', rtrim(rtrim(sprintf('%.2F', $timeout), '0'), '.')), $e);
    }
    return RemoteCallException::connection($errno !== NULL ? sprintf('The connection failed (cURL error %d).', $errno) : 'The connection failed.', $e);
  }

}
