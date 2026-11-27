<?php

/**
 * @file
 * A made-up ERP for tests, served by PHP's built-in web server.
 *
 * Paths:
 * - /prices: prices every SKU at 12.34 USD; needs "Bearer token-live".
 * - /huge: streams two megabytes of JSON without a Content-Length.
 * - /redirect: redirects to a link-local address.
 *
 * Started by HttpJsonLiveServerTest with "php -S 127.0.0.1:PORT". It
 * refuses to run under any other server, so a host that serves PHP files
 * below the docroot cannot be made to stream or redirect with it.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server') {
  http_response_code(404);
  return;
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path === '/redirect') {
  header('Location: http://169.254.169.254/latest/meta-data/', TRUE, 302);
  return;
}

if ($path === '/huge') {
  header('Content-Type: application/json');
  echo '{"items": [], "pad": "';
  for ($i = 0; $i < 2048; $i++) {
    echo str_repeat('x', 1024);
    flush();
  }
  echo '"}';
  return;
}

if ($path === '/prices') {
  if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer token-live') {
    http_response_code(401);
    header('Content-Type: application/json');
    echo '{"error": "unauthorized"}';
    return;
  }
  $request = json_decode((string) file_get_contents('php://input'), TRUE);
  $items = [];
  foreach (is_array($request) && is_array($request['items'] ?? NULL) ? $request['items'] : [] as $item) {
    $items[] = [
      'id' => $item['id'] ?? '',
      'found' => TRUE,
      'amount' => '12.34',
      'currency' => 'USD',
    ];
  }
  header('Content-Type: application/json');
  echo json_encode(['items' => $items]);
  return;
}

http_response_code(404);
