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

if (($argv[1] ?? '') === '--report') {
  try {
    $pending = glob(FINIK_INBOX_DIR.'/*.json') ?: [];
    $failed = glob(FINIK_INBOX_DIR.'/*.json.failed') ?: [];
    printf("Finik inbox: %d pending, %d rejected\n", count($pending), count($failed));
    $config = finik_config();
    if (!$config) { echo "Finik worker Beta configuration unavailable.\n"; exit; }
    $db = ev_db();
    $reasons = [];
    foreach (array_slice(array_merge($pending, $failed), 0, 100) as $file) {
      $raw = file_get_contents($file);
      $body = $raw === false ? null : json_decode($raw);
      $id = $body->fields->paymentId ?? null;
      $row = finik_uuid_valid($id) ? finik_payment($db, $id) : null;
      $reason = match (true) {
        !$body instanceof stdClass => 'invalid_queue_json',
        !finik_uuid_valid($id) => 'missing_or_invalid_payment_id',
        !is_string($body->status ?? null) || !in_array(strtolower($body->status), ['success', 'succeeded'], true) => 'invalid_status',
        !is_string($body->id ?? null) || !preg_match('/^[a-zA-Z0-9_-]{1,180}$/D', $body->id) => 'invalid_operation_id',
        !$row => 'order_not_found',
        $row['environment'] !== 'beta' || $row['item_type'] !== 'test' => 'order_outside_beta_tests',
        $config['account_id'] !== $row['account_id'] => 'configured_account_changed',
        ($body->data->accountId ?? $row['account_id']) !== $row['account_id'] => 'account_mismatch',
        ($body->currency ?? 'KGS') !== $row['currency'] => 'currency_mismatch',
        finik_minor($body->amount ?? null) !== (int)$row['amount_minor'] => 'amount_mismatch',
        $row['status'] === 'paid' && $row['operation_id'] !== $body->id => 'order_already_paid_by_other_operation',
        $row['status'] === 'paid' => 'order_already_confirmed',
        default => 'available_for_processing',
      };
      $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
    }
    ksort($reasons);
    foreach ($reasons as $reason => $count) printf("Finik inbox %s: %d\n", $reason, $count);
    $confirmed = $db->query("SELECT COUNT(*) FROM finik_payment_events WHERE event_name='payment_confirmed'
      AND created_at >= TIMESTAMPADD(DAY,-1,CURRENT_TIMESTAMP)")->fetchColumn();
    printf("Finik confirmations in the last 24 hours: %d\n", $confirmed);
  } catch (Throwable $error) {
    error_log('Finik inbox report unavailable');
  }
  exit;
}

// Concurrent runs may read the same file. finik_confirm locks the order row
// and commits its event only once, so a filesystem lock is unnecessary.
try {
  $pending = array_slice(glob(FINIK_INBOX_DIR.'/*.json') ?: [], 50);
  if (!$pending) exit;
  $config = finik_config();
  if (!$config) exit;
  $db = ev_db();
  foreach ($pending as $file) {
    $raw = @file_get_contents($file);
    if ($raw === false) {
      if (!is_file($file)) continue;
      throw new RuntimeException('Finik notification cannot be read');
    }
    $body = $raw === false ? null : json_decode($raw);
    if (!$body instanceof stdClass) {
      error_log('Invalid queued Finik notification: '.basename($file));
      if (!@rename($file, $file.'.failed') && is_file($file)) exit(1);
      continue;
    }
    $status = finik_confirm($db, $body, $config);
    if ($status === 200) {
      if (!@unlink($file) && is_file($file)) exit(1);
    } else {
      $id = $body->fields->paymentId ?? null;
      error_log('Rejected queued Finik notification: HTTP '.$status.' PaymentId '.(finik_uuid_valid($id) ? $id : '-'));
      if (!@rename($file, $file.'.failed') && is_file($file)) exit(1);
    }
  }
} catch (Throwable $error) {
  $category = $error instanceof PDOException ? 'database' : 'worker';
  error_log('Finik inbox '.$category.' processing interrupted; will retry on next run');
  exit(1);
}
