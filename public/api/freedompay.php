<?php
declare(strict_types=1);
require_once __DIR__.'/finik-storage.php';

const FREEDOMPAY_MERCHANT_ID = '541650';
const FREEDOMPAY_INIT = 'init_payment.php';
const FREEDOMPAY_PROBE_PATH = '/freedompay-probe.php';
const FREEDOMPAY_ORIGIN = 'https://tesla.bosh.kg';
const FREEDOMPAY_PAYMENT_PATH = '/freedompay-payment.php';
const FREEDOMPAY_RESULT_PATH = '/api/freedompay-result.php';
const FREEDOMPAY_TEST_AMOUNT_MINOR = 100;
const FREEDOMPAY_LIFETIME = 300;

function freedompay_acceptance_key(): ?string {
  $file = getenv('FREEDOMPAY_ACCEPTANCE_KEY_FILE') ?: '/home/g143326/.bosh-freedompay-acceptance.key';
  if (!is_file($file)) return null;
  $key = trim(finik_private_file($file));
  if ($key === '' || preg_match('/[\x00-\x20\x7f]/', $key)) {
    throw new RuntimeException('Invalid Freedom Pay acceptance key');
  }
  return $key;
}

function freedompay_signature(string $script, array $fields, string $key): string {
  unset($fields['pg_sig']);
  ksort($fields, SORT_STRING);
  return md5(implode(';', [$script, ...array_values($fields), $key]));
}

function freedompay_probe_checkout(string $key, string $order): array {
  return freedompay_checkout(
    $key, $order, 'Bosh Charge — проверка платёжной страницы', FREEDOMPAY_PROBE_PATH
  );
}

function freedompay_checkout(string $key, string $order, string $description, string $returnPath, string $resultPath = ''): array {
  $returnUrl = FREEDOMPAY_ORIGIN.$returnPath;
  $fields = [
    'pg_merchant_id' => FREEDOMPAY_MERCHANT_ID,
    'pg_order_id' => $order,
    'pg_amount' => sprintf('%d.%02d', intdiv(FREEDOMPAY_TEST_AMOUNT_MINOR, 100), FREEDOMPAY_TEST_AMOUNT_MINOR % 100),
    'pg_currency' => 'KGS',
    'pg_description' => $description,
    'pg_testing_mode' => '0',
    'pg_lifetime' => (string) FREEDOMPAY_LIFETIME,
    'pg_salt' => bin2hex(random_bytes(16)),
    'pg_check_url' => '',
    'pg_result_url' => $resultPath === '' ? '' : FREEDOMPAY_ORIGIN.$resultPath,
    'pg_request_method' => 'POST',
    'pg_success_url_method' => 'GET',
    'pg_failure_url_method' => 'GET',
    'pg_success_url' => $returnUrl,
    'pg_failure_url' => $returnUrl,
  ];
  $fields['pg_sig'] = freedompay_signature(FREEDOMPAY_INIT, $fields, $key);

  $response = '';
  $curl = curl_init('https://api.freedompay.kg/'.FREEDOMPAY_INIT);
  curl_setopt_array($curl, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
    CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT => 12,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response): int {
      if (strlen($response) + strlen($chunk) > 65536) return 0;
      $response .= $chunk;
      return strlen($chunk);
    },
  ]);
  $ok = curl_exec($curl);
  $http = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
  curl_close($curl);
  if ($ok === false || $http !== 200) throw new RuntimeException('Freedom Pay transport failure');

  return freedompay_parse_checkout($response, $key);
}

function freedompay_parse_checkout(string $response, string $key): array {
  if (stripos($response, '<!DOCTYPE') !== false) throw new RuntimeException('Unexpected XML doctype');
  $xml = simplexml_load_string($response, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
  if ($xml === false || $xml->getName() !== 'response') throw new RuntimeException('Invalid Freedom Pay response');

  $reply = [];
  foreach ($xml->children() as $name => $field) {
    if (isset($reply[$name]) || $field->count() > 0) throw new RuntimeException('Unexpected response fields');
    $reply[$name] = (string) $field;
  }
  if (!hash_equals(freedompay_signature(FREEDOMPAY_INIT, $reply, $key), $reply['pg_sig'] ?? '')) {
    throw new RuntimeException('Invalid Freedom Pay response signature');
  }
  if (($reply['pg_status'] ?? '') !== 'ok') {
    $code = $reply['pg_error_code'] ?? '';
    return ['error_code' => ctype_digit($code) ? $code : 'unknown'];
  }

  $id = $reply['pg_payment_id'] ?? '';
  $url = $reply['pg_redirect_url'] ?? '';
  if (!preg_match('/^[0-9]{1,32}$/D', $id) || strlen($url) > 2048
      || !preg_match('~^https://(?:[a-z0-9-]+\.)*freedompay\.kg(?=/|\?)[^\x00-\x20\x7f]*$~iD', $url)
      || str_contains($url, chr(92))) {
    throw new RuntimeException('Unexpected Freedom Pay checkout');
  }
  return ['payment_id' => $id, 'checkout_url' => $url];
}

function freedompay_record_result(PDO $db, array $fields): string {
  $order = $fields['pg_order_id'] ?? '';
  $provider = $fields['pg_payment_id'] ?? '';
  $outcome = $fields['pg_result'] ?? '';
  $amount = $fields['pg_amount'] ?? '';
  if (!preg_match('/^[0-9a-f]{32}$/D', $order)
      || !preg_match('/^[0-9]{1,32}$/D', $provider)
      || !preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,2}))?$/D', $amount, $parts)
      || !in_array($outcome, ['0', '1', '2'], true)
      || ($fields['pg_merchant_id'] ?? FREEDOMPAY_MERCHANT_ID) !== FREEDOMPAY_MERCHANT_ID
      || ($fields['pg_testing_mode'] ?? '0') !== '0') {
    return 'error';
  }
  $minor = (int)$parts[1] * 100 + (int)str_pad($parts[2] ?? '', 2, '0');
  $db->beginTransaction();
  try {
    $query = $db->prepare('SELECT amount_minor, currency, status, provider_id FROM freedompay_payments WHERE id=? FOR UPDATE');
    $query->execute([$order]);
    $payment = $query->fetch();
    if (!$payment || (int)$payment['amount_minor'] !== $minor
        || $payment['currency'] !== ($fields['pg_currency'] ?? '')
        || ($payment['provider_id'] !== null && $payment['provider_id'] !== $provider)) {
      $db->rollBack();
      return 'error';
    }

    $status = $payment['status'];
    if ($status !== 'paid') {
      $status = match ($outcome) {
        '1' => ($fields['pg_captured'] ?? '1') === '1' ? 'paid' : 'pending',
        '0' => 'failed',
        default => $status === 'failed' ? 'failed' : 'pending',
      };
    }
    $update = $db->prepare("UPDATE freedompay_payments SET status=?, provider_id=?,
      paid_at=CASE WHEN ?='paid' THEN COALESCE(paid_at, UTC_TIMESTAMP()) ELSE paid_at END WHERE id=?");
    $update->execute([$status, $provider, $status, $order]);
    $db->commit();
    return 'ok';
  } catch (Throwable $error) {
    if ($db->inTransaction()) $db->rollBack();
    if ($error instanceof PDOException && ($error->errorInfo[1] ?? null) === 1062) return 'error';
    throw $error;
  }
}
