<?php
declare(strict_types=1);
require_once __DIR__.'/account-bootstrap.php';
require_once __DIR__.'/finik-storage.php';
require_once __DIR__.'/finik-inbox.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method !== 'POST') {
  header('Allow: POST');
  ev_response(405, ['error' => 'method_not_allowed']);
}
[$path, $query] = array_pad(explode('?', $_SERVER['REQUEST_URI'] ?? '', 2), 2, '');
if ($path !== FINIK_WEBHOOK_PATH) ev_response(400, ['error' => 'invalid_path']);

try {
  $config = finik_config();
  if (!$config) ev_response(503, ['error' => 'finik_disabled']);
  $raw = file_get_contents('php://input', false, null, 0, 32769);
  if ($raw === false || strlen($raw) > 32768) ev_response(413, ['error' => 'request_too_large']);
  $body = finik_verified_webhook($config, getallheaders(), $raw, $config['mode'] === 'production' ? $config['verification_key'] : FINIK_BETA_WEBHOOK_PUBLIC_KEY, $method, $path, $query);
  if (!$body) ev_response(401, ['error' => 'invalid_signature']);
  finik_inbox_save(FINIK_INBOX_DIR, $body, $config['mode']);
  ev_response(200, ['ok' => true]);
} catch (InvalidArgumentException $error) {
  ev_response(400, ['error' => 'invalid_query']);
} catch (Throwable $error) {
  error_log('Finik webhook processing failed');
  ev_response(503, ['error' => 'service_unavailable']);
}
