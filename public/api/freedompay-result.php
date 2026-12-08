<?php
declare(strict_types=1);
require_once __DIR__.'/account-bootstrap.php';
require_once __DIR__.'/freedompay.php';

header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  header('Allow: POST');
  ev_response(405, ['error' => 'method_not_allowed']);
}

try {
  $key = freedompay_acceptance_key();
  if ($key === null) ev_response(503, ['error' => 'service_unavailable']);
  $fields = $_POST;
  foreach ($fields as $value) {
    if (!is_string($value)) ev_response(400, ['error' => 'invalid_payload']);
  }
  $script = basename(FREEDOMPAY_RESULT_PATH);
  $salt = $fields['pg_salt'] ?? '';
  if ($salt === '' || strlen($salt) > 255
      || !hash_equals(freedompay_signature($script, $fields, $key), $fields['pg_sig'] ?? '')) {
    ev_response(401, ['error' => 'invalid_signature']);
  }

  $status = freedompay_record_result(ev_db(), $fields);
  $reply = ['pg_status' => $status, 'pg_salt' => $salt];
  $reply['pg_sig'] = freedompay_signature($script, $reply, $key);
  header('Content-Type: application/xml; charset=utf-8');
  echo '<?xml version="1.0" encoding="UTF-8"?><response>';
  foreach ($reply as $name => $value) {
    echo '<'.$name.'>'.htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</'.$name.'>';
  }
  echo '</response>';
} catch (Throwable $error) {
  error_log('Freedom Pay callback processing failed');
  ev_response(503, ['error' => 'service_unavailable']);
}
