<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}
require_once __DIR__.'/account-bootstrap.php';
require_once __DIR__.'/finik-storage.php';
require_once __DIR__.'/finik-inbox.php';

if (($argv[1] ?? '') === '--check') {
  exit(is_dir(FINIK_INBOX_DIR) && is_writable(FINIK_INBOX_DIR) ? 0 : 1);
}

$lock = fopen(FINIK_INBOX_DIR.'/.worker.lock', 'c');
if (!$lock) exit(1);
if (!flock($lock, LOCK_EX | LOCK_NB)) exit;

try {
  $pending = array_slice(glob(FINIK_INBOX_DIR.'/*.json') ?: [], 50);
  if (!$pending) exit;
  $config = finik_config();
  if (!$config) exit;
  $db = ev_db();
  foreach ($pending as $file) {
    $raw = file_get_contents($file);
    $body = $raw === false ? null : json_decode($raw);
    if (!$body instanceof stdClass) {
      error_log('Invalid queued Finik notification: '.basename($file));
      if (!rename($file, $file.'.failed')) exit(1);
      continue;
    }
    $status = finik_confirm($db, $body, $config);
    if ($status === 200) {
      if (!unlink($file)) exit(1);
    } else {
      $id = $body->fields->paymentId ?? null;
      error_log('Rejected queued Finik notification: HTTP '.$status.' PaymentId '.(finik_uuid_valid($id) ? $id : '-'));
      if (!rename($file, $file.'.failed')) exit(1);
    }
  }
} catch (Throwable $error) {
  error_log('Finik inbox processing interrupted; will retry on next run');
  exit(1);
} finally {
  fclose($lock);
}
