<?php
declare(strict_types=1);
require_once __DIR__.'/finik-storage.php';

const FREEDOMPAY_MERCHANT_ID = '541650';
const FREEDOMPAY_INIT = 'init_payment.php';
const FREEDOMPAY_PROBE_PATH = '/freedompay-probe.php';
const FREEDOMPAY_PROBE_LIFETIME = 300;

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
  $returnUrl = 'https://tesla.bosh.kg'.FREEDOMPAY_PROBE_PATH;
  $fields = [
    'pg_merchant_id' => FREEDOMPAY_MERCHANT_ID,
    'pg_order_id' => $order,
    'pg_amount' => '1.00',
    'pg_currency' => 'KGS',
    'pg_description' => 'Bosh Charge — проверка платёжной страницы',
    'pg_testing_mode' => '0',
    'pg_lifetime' => (string) FREEDOMPAY_PROBE_LIFETIME,
    'pg_salt' => bin2hex(random_bytes(16)),
    'pg_check_url' => '',
    'pg_result_url' => '',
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
  if (!ctype_digit($id) || strlen($url) > 2048
      || !preg_match('~^https://(?:[a-z0-9-]+\.)*freedompay\.kg(?=/|\?)[^\x00-\x20\x7f]*$~iD', $url)
      || str_contains($url, chr(92))) {
    throw new RuntimeException('Unexpected Freedom Pay checkout');
  }
  return ['payment_id' => $id, 'checkout_url' => $url];
}
