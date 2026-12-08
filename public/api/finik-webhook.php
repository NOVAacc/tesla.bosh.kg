<?php
declare(strict_types=1);
require_once __DIR__.'/account-bootstrap.php';
require_once __DIR__.'/finik-storage.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  header('Allow: POST');
  ev_response(405, ['error' => 'method_not_allowed']);
}
if (($_SERVER['REQUEST_URI'] ?? '') !== FINIK_WEBHOOK_PATH) ev_response(400, ['error' => 'invalid_path']);

try {
  $config = finik_config();
  if (!$config) ev_response(503, ['error' => 'beta_disabled']);
  $raw = file_get_contents('php://input', false, null, 0, 32769);
  if ($raw === false || strlen($raw) > 32768) ev_response(413, ['error' => 'request_too_large']);
  $body = finik_verified_webhook($config, getallheaders(), $raw);
  if (!$body) ev_response(401, ['error' => 'invalid_signature']);
  $status = finik_confirm(ev_db(), $body, $config);
  ev_response($status, ['ok' => $status === 200]);
} catch (Throwable $error) {
  error_log('Finik beta webhook processing failed');
  ev_response(503, ['error' => 'service_unavailable']);
}
