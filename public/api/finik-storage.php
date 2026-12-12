<?php
declare(strict_types=1);

// Finik Web SDK reference: public verification key for Beta callbacks.
const FINIK_BETA_WEBHOOK_PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAwlrlKz/8gLWd1ARWGA/8
o3a3Qy8G+hPifyqiPosiTY6nCHovANMIJXk6DH4qAqqZeLu8pLGxudkPbv8dSyG7
F9PZEAryMPzjoB/9P/F6g0W46K/FHDtwTM3YIVvstbEbL19m8yddv/xCT9JPPJTb
LsSTVZq5zCqvKzpupwlGS3Q3oPyLAYe+ZUn4Bx2J1WQrBu3b08fNaR3E8pAkCK27
JqFnP0eFfa817VCtyVKcFHb5ij/D0eUP519Qr/pgn+gsoG63W4pPHN/pKwQUUiAy
uLSHqL5S2yu1dffyMcMVi9E/Q2HCTcez5OvOllgOtkNYHSv9pnrMRuws3u87+hNT
ZwIDAQAB
-----END PUBLIC KEY-----
PEM;

// https://www.finik.kg/documentation/web-sdk/reference/ — Прод
const FINIK_PRODUCTION_WEBHOOK_PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAuF/PUmhMPPidcMxhZBPb
BSGJoSphmCI+h6ru8fG8guAlcPMVlhs+ThTjw2LHABvciwtpj51ebJ4EqhlySPyT
hqSfXI6Jp5dPGJNDguxfocohaz98wvT+WAF86DEglZ8dEsfoumojFUy5sTOBdHEu
g94B4BbrJvjmBa1YIx9Azse4HFlWhzZoYPgyQpArhokeHOHIN2QFzJqeriANO+wV
aUMta2AhRVZHbfyJ36XPhGO6A5FYQWgjzkI65cxZs5LaNFmRx6pjnhjIeVKKgF99
4OoYCzhuR9QmWkPl7tL4Kd68qa/xHLz0Psnuhm0CStWOYUu3J7ZpzRK8GoEXRcr8
tQIDAQAB
-----END PUBLIC KEY-----
PEM;

const FINIK_PRODUCTION_HOST = 'api.acquiring.averspay.kg';
const FINIK_PROBE_PATH = '/finik-production-probe.php';
const FINIK_BETA_HOST = 'beta.api.acquiring.averspay.kg';
const FINIK_CREATE_PATH = '/v1/payment';
const FINIK_WEBHOOK_PATH = '/api/finik-webhook.php';
const FINIK_CHECKOUT_PATH = '/finik-payment.php';

function finik_uuid_valid(mixed $id): bool {
  return is_string($id) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $id) === 1;
}

function finik_uuid(): string {
  $bytes = random_bytes(16);
  $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
  $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
  return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

function finik_private_file(string $path, bool $private = true): string {
  $file = realpath($path);
  $roots = [realpath(dirname(__DIR__))];
  $checkout = dirname(__DIR__, 2);
  if (file_exists($checkout.'/.git')) $roots[] = realpath($checkout);
  if (!empty($_SERVER['DOCUMENT_ROOT'])) $roots[] = realpath($_SERVER['DOCUMENT_ROOT']);
  foreach ($roots as $root) {
    if ($root && $file && str_starts_with($file, rtrim($root, '/').'/')) {
      throw new RuntimeException('Finik keys must be outside the website and repository');
    }
  }
  if (!$file || !is_file($file) || !is_readable($file) || ($private && (fileperms($file) & 0077))) {
    throw new RuntimeException('Finik private configuration unavailable');
  }
  $contents = file_get_contents($file, false, null, 0, 32769);
  if ($contents === false || strlen($contents) > 32768) throw new RuntimeException('Invalid Finik configuration file');
  return $contents;
}

function finik_live_file(): string {
  return getenv('FINIK_PRODUCTION_CONFIG') ?: '/home/g143326/.bosh-finik-production.json';
}

// A production installation keeps its entitlements even while checkout is paused.
function finik_environment(): string {
  return getenv('FINIK_PRODUCTION_CONFIG') || is_file(finik_live_file()) ? 'production' : 'beta';
}

function finik_config(bool $productionProbe = false): ?array {
  $mode = $productionProbe ? 'production_probe' : finik_environment();
  $file = $productionProbe
    ? (getenv('FINIK_PROBE_CONFIG') ?: '/home/g143326/.bosh-finik-production-probe.json')
    : ($mode === 'production' ? finik_live_file() : (getenv('FINIK_BETA_CONFIG') ?: '/home/g143326/.bosh-finik-beta.json'));
  if (!is_file($file)) return null;
  $config = json_decode(finik_private_file($file), true, 16, JSON_THROW_ON_ERROR);
  if (($config['mode'] ?? null) !== $mode) return null;
  $origin = $config['origin'] ?? '';
  if (!is_string($origin) || preg_match('~^https://[a-z0-9]+(?:[.-][a-z0-9]+)+$~D', $origin) !== 1
      || !finik_uuid_valid($config['account_id'] ?? null)
      || !is_string($config['api_key'] ?? null) || preg_match('/^[!-~]+$/D', $config['api_key']) !== 1
      || !is_string($config['private_key_path'] ?? null)) {
    throw new RuntimeException('Invalid Finik settings');
  }
  if ($mode === 'production') {
    $key = isset($config['webhook_key_path'])
      ? finik_private_file($config['webhook_key_path'], false)
      : FINIK_PRODUCTION_WEBHOOK_PUBLIC_KEY;
    $public = openssl_pkey_get_public($key);
    if ($origin !== 'https://tesla.bosh.kg' || !$public
        || openssl_pkey_get_details($public)['key'] === openssl_pkey_get_details(openssl_pkey_get_public(FINIK_BETA_WEBHOOK_PUBLIC_KEY))['key']
        || !openssl_pkey_get_private(finik_private_file($config['private_key_path']))) {
      throw new RuntimeException('Invalid production Finik settings');
    }
    $config['verification_key'] = $key;
  }
  return $config;
}

function finik_checkout_enabled(?array $config): bool {
  return $config && ($config['mode'] === 'beta' ||
    ($config['mode'] === 'production' && ($config['checkout_enabled'] ?? false) === true));
}

function finik_json(object $body): string {
  $fields = get_object_vars($body);
  // Finik's SDK uses localeCompare on top-level JSON keys.
  static $collator = null;
  if ($collator === null && class_exists(Collator::class)) $collator = new Collator('en_US');
  uksort($fields, static function (string $left, string $right) use ($collator): int {
    if ($collator !== null) {
      $order = $collator->compare($left, $right);
      if ($order !== false) return $order;
    }
    // The documented Finik field names are ASCII. Lowercase sorts first on a case-only tie.
    return strcasecmp($left, $right) ?: strcmp($right, $left);
  });
  return json_encode((object)$fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
}

function finik_canonical_query(string $rawQuery): string {
  if ($rawQuery === '') return '';
  $parameters = [];
  foreach (explode('&', $rawQuery) as $parameter) {
    if ($parameter === '') continue;
    [$name, $value] = array_pad(explode('=', $parameter, 2), 2, '');
    $name = urldecode($name);
    if (array_key_exists($name, $parameters)) {
      throw new InvalidArgumentException('Ambiguous Finik query parameter');
    }
    $parameters[$name] = urldecode($value);
  }
  ksort($parameters, SORT_STRING);
  $parts = [];
  foreach ($parameters as $name => $value) {
    $parts[] = finik_encode_uri((string)$name).'='.finik_encode_uri($value);
  }
  return implode('&', $parts);
}

function finik_encode_uri(string $value): string {
  // Match encodeURI(decodeURI(value)) in Finik's authorizer.
  $literal = ";/?:@&=+$,#";
  $decoded = preg_replace_callback('/%([a-fA-F0-9]{2})/', static function (array $match) use ($literal): string {
    $character = chr(hexdec($match[1]));
    return str_contains($literal, $character) ? $match[0] : $character;
  }, $value);
  $reserved = [];
  foreach (str_split($literal."!'()*") as $character) $reserved[rawurlencode($character)] = $character;
  return strtr(rawurlencode($decoded), $reserved);
}

function finik_signature_input(
  string $path,
  array $headers,
  object $body,
  string $method = 'POST',
  string $rawQuery = ''
): string {
  $host = array_change_key_case($headers, CASE_LOWER)['host'] ?? '';
  $apiHeaders = array_filter($headers, static fn (string $name): bool => str_starts_with(strtolower($name), 'x-api-'), ARRAY_FILTER_USE_KEY);
  ksort($apiHeaders, SORT_STRING);
  $signed = ['host:'.$host];
  foreach ($apiHeaders as $name => $value) $signed[] = strtolower($name).':'.$value;
  $parts = [strtolower($method), $path, implode('&', $signed)];
  $query = finik_canonical_query($rawQuery);
  if ($query !== '') $parts[] = $query;
  $parts[] = finik_json($body);
  return implode("\n", $parts);
}

function finik_checkout_url(string $url): bool {
  return preg_match('~^https://(?:qr\.finik(?:\.kg)?|beta\.qr\.finik\.kg)/[^\x00-\x20\x7f\\\\<>"]+$~D', $url) === 1 && strlen($url) <= 2048;
}

function finik_environment_url(string $url, string $mode): bool {
  return finik_checkout_url($url) && ($mode === 'beta' || in_array(parse_url($url, PHP_URL_HOST), ['qr.finik.kg', 'qr.finik'], true));
}

function finik_payload(array $payment, array $config): object {
  $productionProbe = $config['mode'] === 'production_probe';
  $returnPath = $productionProbe ? FINIK_PROBE_PATH : FINIK_CHECKOUT_PATH.'?id='.$payment['id'];
  return (object)[
    'Amount' => (int)$payment['amount_minor'] / 100,
    'CardType' => 'FINIK_QR',
    'Currency' => 'KGS',
    'PaymentId' => $payment['id'],
    'RedirectUrl' => $config['origin'].$returnPath,
    'Lang' => 'ru',
    'Data' => (object)[
      'accountId' => $payment['account_id'],
      'name_en' => $productionProbe ? 'Bosh Charge QR check' : ($config['mode'] === 'production' ? 'Bosh Charge - Charge Radar' : 'Bosh Charge Beta'),
      'webhookUrl' => $config['origin'].FINIK_WEBHOOK_PATH,
      'endDate' => strtotime($payment['expires_at'].' UTC') * 1000,
    ],
  ];
}

// Only expose known diagnostic words to the authenticated operator.
// Never echo unknown values, IDs, URLs, request headers or arbitrary gateway JSON.
function finik_probe_hint(string $response): ?string {
  $hint = finik_error_hint($response);
  if ($hint !== 'Finik вернул ошибку. Подробности уточняются по ID запроса.') return $hint;
  $data = json_decode($response, true, 16);
  $message = $data['ErrorMessage'] ?? $data['errorMessage'] ?? $data['message'] ?? null;
  if (!is_string($message)) return $hint;
  $words = explode(' ', 'a an the no of in from to is are was has been be not for this that and or with on by as at you your does do can cannot must have only please check contact support error failed failure unable could try again later internal server unexpected occurred request response invalid valid incorrect disabled inactive enabled active status blocked closed frozen expired suspended deleted found exist exists missing required provided allowed available unavailable authorized unauthorized forbidden access denied permission permissions unable sufficient insufficient funds balance negative limit exceeded minimum maximum lower greater less than equal too low high amount commission fee currency kgs account accountid id user owner merchant business company organization client customer partner recipient receiver sender payer wallet bank provider acquiring service services transaction operation payment payments paymentid order duplicate already created create creating process processing processed registered registration register linked connected belong belongs associated assigned match key api apikey signature public private type web card cardtype finik qr webhook webhookurl redirecturl url data field parameter value format name timestamp date enddate time timeout verification verified identification identified contract agreement enabled configured configuration default personal corporate legal entity number phone code gateway bad wrong supply specify set supplied supported found completed successful pending restricted restriction restrictions');
  $tokens = preg_split('/[[:space:]:,.;!()]+/', strtolower(substr($message, 0, 400)), 40, PREG_SPLIT_NO_EMPTY);
  $safe = [];
  foreach ($tokens as $word) {
    if (in_array($word, $words, true)) $safe[] = $word;
    elseif (end($safe) !== '…') $safe[] = '…';
  }
  return count(array_diff($safe, ['…'])) >= 2 ? 'Finik: '.implode(' ', $safe) : $hint;
}

function finik_error_hint(string $response): ?string {
  $error = json_decode($response, true, 16);
  if (!is_array($error)) return null;
  $message = $error['ErrorMessage'] ?? $error['errorMessage'] ?? $error['message'] ?? null;
  if (!is_string($message)) return null;
  $message = strtolower($message);
  foreach ([
    'account status must be enabled' => 'Finik требует статус счёта Enabled.',
    'account status must be' => 'Finik отклонил статус счёта. Уточните требуемый статус по ID запроса.',
    'account is not provided' => 'Счёт Finik недоступен.',
    'account id is required' => 'Finik требует ID счёта.',
    'invalid signature' => 'Finik отклонил подпись запроса.',
    'valid unix timestamp' => 'Finik отклонил метку времени.',
    'unable to process the payment request' => 'Finik не смог обработать платёж. Подробности уточняются по ID запроса.',
    'forbidden' => 'Finik отклонил доступ к API.',
  ] as $fragment => $hint) {
    if (str_contains($message, $fragment)) return $hint;
  }
  return 'Finik вернул ошибку. Подробности уточняются по ID запроса.';
}

function finik_request_checkout(array $payment, array $config): array {
  $body = finik_payload($payment, $config);
  $key = openssl_pkey_get_private(finik_private_file($config['private_key_path']));
  $timestamp = (string)(int)floor(microtime(true) * 1000);
  $host = match ($config['mode']) {
    'production', 'production_probe' => FINIK_PRODUCTION_HOST,
    'beta' => FINIK_BETA_HOST,
  };
  $headers = ['host' => $host, 'x-api-key' => $config['api_key'], 'x-api-timestamp' => $timestamp];
  if (!$key || openssl_pkey_get_details($key)['type'] !== OPENSSL_KEYTYPE_RSA
      || !openssl_sign(finik_signature_input(FINIK_CREATE_PATH, $headers, $body), $signature, $key, OPENSSL_ALGO_SHA256)) {
    throw new RuntimeException('Could not sign Finik request');
  }
  $location = '';
  $response = '';
  $requestId = null;
  $curl = curl_init('https://'.$host.FINIK_CREATE_PATH);
  curl_setopt_array($curl, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => finik_json($body),
    CURLOPT_HTTPHEADER => [
      'Content-Type: application/json',
      'x-api-key: '.$headers['x-api-key'],
      'x-api-timestamp: '.$timestamp,
      'signature: '.base64_encode($signature),
    ],
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_CONNECTTIMEOUT => 4,
    CURLOPT_TIMEOUT => 10,
    CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$location, &$requestId): int {
      if (stripos($line, 'Location:') === 0) $location = trim(substr($line, 9));
      if (stripos($line, 'x-amzn-requestid:') === 0) {
        $candidate = trim(substr($line, strlen('x-amzn-requestid:')));
        if (finik_uuid_valid($candidate)) $requestId = $candidate;
      }
      return strlen($line);
    },
    CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response): int {
      $response .= substr($chunk, 0, 4096 - strlen($response));
      return strlen($chunk);
    },
  ]);
  $sent = curl_exec($curl);
  $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
  curl_close($curl);
  $url = $sent && $status === 302 && finik_environment_url($location, $config['mode']) ? $location : null;
  return [$url, $status ?: null, [
    'request_id' => $requestId,
    'error_hint' => match (true) {
      $url !== null => null,
      !$sent => 'Соединение с Finik прервалось.',
      $status === 302 => 'Finik вернул перенаправление без разрешённой платёжной ссылки.',
      default => $config['mode'] === 'production_probe' ? finik_probe_hint($response) : finik_error_hint($response),
    },
  ]];
}

function finik_event(PDO $db, string $id, string $event, ?int $status = null): void {
  $db->prepare('INSERT INTO finik_payment_events (payment_id,event_name,http_status) VALUES (?,?,?)')
    ->execute([$id, $event, $status]);
}

function finik_payment(PDO $db, string $id, bool $lock = false): ?array {
  $query = $db->prepare('SELECT * FROM finik_payments WHERE id=?'.($lock ? ' FOR UPDATE' : ''));
  $query->execute([$id]);
  return $query->fetch() ?: null;
}

const FINIK_LEGACY_PILOT_SERVICE = 'finik-beta-service-1';
const FINIK_PILOT_SERVICE = 'charge-radar-30d';
const FINIK_PILOT_SERVICE_NAME = 'Радар зарядок';
const FINIK_PILOT_SERVICE_AMOUNT = 10000;

function finik_pilot_service_allowed(PDO $db, int $owner): bool {
  $query = $db->prepare('SELECT owner_id FROM finik_pilot_service_users WHERE owner_id=?');
  $query->execute([$owner]);
  return $query->fetchColumn() !== false;
}

function finik_paid_services_public(PDO $db, bool $lock = false): bool {
  return (int)$db->query('SELECT public_visible FROM paid_service_settings WHERE id=1'.($lock ? ' FOR UPDATE' : ''))
    ->fetchColumn() === 1;
}

function finik_pilot_service_offered(PDO $db, int $owner, bool $lock = false): bool {
  return finik_paid_services_public($db, $lock) || finik_pilot_service_allowed($db, $owner);
}

function finik_pilot_service_payment(PDO $db, int $owner): ?array {
  $query = $db->prepare("SELECT id,status,access_paused,UNIX_TIMESTAMP() + TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(),
      paid_at + INTERVAL 30 DAY) AS access_expires FROM finik_payments
    WHERE owner_id=? AND environment=? AND item_type='service' AND item_ref=?
      AND ((status='paid' AND paid_at > UTC_TIMESTAMP() - INTERVAL 30 DAY)
        OR (status<>'paid' AND expires_at > UTC_TIMESTAMP()))
    ORDER BY (status='paid') DESC, paid_at DESC, created_at DESC, id DESC LIMIT 1");
  $query->execute([$owner, finik_environment(), FINIK_PILOT_SERVICE]);
  return $query->fetch() ?: null;
}

function finik_set_subscription_paused(PDO $db, string $paymentId, bool $paused): void {
  $query = $db->prepare("UPDATE finik_payments SET access_paused=?
    WHERE id=? AND environment=? AND item_type='service' AND item_ref=? AND status='paid'
      AND paid_at > UTC_TIMESTAMP() - INTERVAL 30 DAY");
  $query->execute([(int)$paused, $paymentId, finik_environment(), FINIK_PILOT_SERVICE]);
}

function finik_create_test(PDO $db, int $owner, string $id, array $config, bool $service = false, bool $pilot = false): string {
  $mode = $config['mode'] ?? 'beta';
  if ($mode !== finik_environment() || ($mode === 'production' && (!$pilot || !finik_checkout_enabled($config)))) {
    throw new RuntimeException('Finik checkout unavailable');
  }
  $itemType = ($service || $pilot) ? 'service' : 'test';
  $itemRef = $pilot ? FINIK_PILOT_SERVICE : ($service ? 'finik-beta-service' : 'finik-beta');
  $itemName = $pilot ? FINIK_PILOT_SERVICE_NAME : ($service ? 'Тестовая услуга' : 'Тестовая оплата');
  $amount = $pilot ? FINIK_PILOT_SERVICE_AMOUNT : 100;
  $db->beginTransaction();
  try {
    if ($pilot) {
      if (!finik_pilot_service_offered($db, $owner, true)) throw new RuntimeException('Finik pilot access unavailable');
      $existing = finik_pilot_service_payment($db, $owner);
      if ($existing) {
        $db->commit();
        return $existing['id'];
      }
    }
    // The unique payment ID claims the request before any network call.
    $sql = "INSERT INTO finik_payments
      (id,owner_id,environment,item_type,item_ref,item_name,amount_minor,account_id,expires_at)
      VALUES (?,?,?,?,?,?,?,?,UTC_TIMESTAMP() + INTERVAL 15 MINUTE)";
    $db->prepare($sql)->execute([$id, $owner, $mode, $itemType, $itemRef, $itemName, $amount, $config['account_id']]);
    finik_event($db, $id, 'created');
    $db->commit();
  } catch (Throwable $error) {
    $db->rollBack();
    if ($error instanceof PDOException && ($error->errorInfo[1] ?? null) === 1062) {
      $existing = finik_payment($db, $id);
      if ($existing && $existing['environment'] === $mode && (int)$existing['owner_id'] === $owner && $existing['item_ref'] === $itemRef) return $id;
    }
    throw $error;
  }

  try {
    [$url, $http] = finik_request_checkout(finik_payment($db, $id), $config);
  } catch (Throwable $error) {
    $url = $http = null;
    error_log('Finik checkout request failed');
  }
  $db->beginTransaction();
  try {
    // A callback may have confirmed the payment before the create response arrived.
    $db->prepare("UPDATE finik_payments SET status=?, checkout_url=? WHERE id=? AND status='creating'")
      ->execute([$url ? 'awaiting' : 'uncertain', $url, $id]);
    finik_event($db, $id, $url ? 'checkout_ready' : 'checkout_uncertain', $http);
    $db->commit();
  } catch (Throwable $error) {
    $db->rollBack();
    throw $error;
  }
  return $id;
}

function finik_verified_webhook(
  array $config,
  array $headers,
  string $raw,
  string $publicKey = FINIK_BETA_WEBHOOK_PUBLIC_KEY,
  string $method = 'POST',
  string $path = FINIK_WEBHOOK_PATH,
  string $rawQuery = ''
): ?object {
  $lookup = array_change_key_case($headers, CASE_LOWER);
  if (($lookup['host'] ?? '') !== parse_url($config['origin'], PHP_URL_HOST)) return null;
  $signature = base64_decode($lookup['signature'] ?? '', true);
  $body = json_decode($raw, false, 32);
  if (!$signature || !$body instanceof stdClass) return null;
  $key = openssl_pkey_get_public($publicKey);
  if (!$key) throw new RuntimeException('Invalid Finik webhook public key');
  $canonical = finik_signature_input($path, $headers, $body, $method, $rawQuery);
  if (openssl_verify($canonical, $signature, $key, OPENSSL_ALGO_SHA256) === 1) return $body;
  if (strlen($signature) === 256) {
    $timestamp = $lookup['x-api-timestamp'] ?? '';
    $paymentId = $body->fields->paymentId ?? null;
    error_log(sprintf(
      'Finik signature mismatch method=%s path=%s timestamp=%s paymentId=%s canonical_sha256=%s body_sha256=%s',
      $method,
      $path,
      preg_match('/^[0-9]{10,14}$/D', $timestamp) === 1 ? $timestamp : '-',
      finik_uuid_valid($paymentId) ? $paymentId : '-',
      hash('sha256', $canonical),
      hash('sha256', $raw)
    ));
  }
  return null;
}

function finik_minor(mixed $value): ?int {
  if (!is_int($value) && !is_float($value)) return null;
  $scaled = $value * 100;
  if ($scaled < 1 || $scaled > 4294967295 || abs($scaled - round($scaled)) > 0.000001) return null;
  return (int)round($scaled);
}

function finik_confirm(PDO $db, object $body, array $config): int {
  $id = $body->fields->paymentId ?? null;
  $operation = $body->id ?? null;
  if (!finik_uuid_valid($id) || !is_string($operation) || !preg_match('/^[a-zA-Z0-9_-]{1,180}$/D', $operation)
      || !is_string($body->status ?? null) || !in_array(strtolower($body->status), ['success', 'succeeded'], true)) return 422;

  $db->beginTransaction();
  try {
    $row = finik_payment($db, $id, true);
    if (!$row) {
      $db->rollBack();
      return 404;
    }
    $account = $body->data->accountId ?? $row['account_id'];
    $currency = $body->currency ?? 'KGS';
    $supportedItem = $row['item_type'] === 'test'
      || ($row['item_type'] === 'service' && in_array($row['item_ref'], ['finik-beta-service', FINIK_LEGACY_PILOT_SERVICE, FINIK_PILOT_SERVICE], true));
    $mode = $config['mode'] ?? 'beta';
    if ($row['environment'] !== $mode || ($body->verifiedEnvironment ?? 'beta') !== $mode || !$supportedItem
        || ($mode === 'production' && ($row['item_type'] !== 'service' || $row['item_ref'] !== FINIK_PILOT_SERVICE
          || (int)$row['amount_minor'] !== FINIK_PILOT_SERVICE_AMOUNT || !isset($body->data->accountId)
          || $currency !== 'KGS' || strtolower($body->status) !== 'succeeded'))
        || $config['account_id'] !== $row['account_id'] || $account !== $row['account_id']
        || $currency !== $row['currency'] || finik_minor($body->amount ?? null) !== (int)$row['amount_minor']) {
      finik_event($db, $id, 'webhook_mismatch');
      $db->commit();
      return 422;
    }
    if ($row['status'] === 'paid') {
      $sameOperation = $row['operation_id'] === $operation;
      if (!$sameOperation) finik_event($db, $id, 'webhook_conflict');
      $db->commit();
      return $sameOperation ? 200 : 409;
    }
    $db->prepare("UPDATE finik_payments SET status='paid', paid_at=UTC_TIMESTAMP(), operation_id=? WHERE id=?")
      ->execute([$operation, $id]);
    finik_event($db, $id, 'payment_confirmed');
    $db->commit();
    return 200;
  } catch (Throwable $error) {
    $db->rollBack();
    if ($error instanceof PDOException && ($error->errorInfo[1] ?? null) === 1062) {
      finik_event($db, $id, 'webhook_conflict');
      return 409;
    }
    throw $error;
  }
}

function finik_display_status(array $payment): string {
  return match ($payment['status']) {
    'paid' => 'Оплата подтверждена',
    'uncertain' => 'Ответ Finik не подтверждён',
    'creating' => 'Ожидаем ответ Finik',
    default => strtotime($payment['expires_at'].' UTC') <= time() ? 'Срок оплаты истёк · подтверждение не получено' : 'Ожидаем оплату',
  };
}
