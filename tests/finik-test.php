<?php
declare(strict_types=1);
require_once __DIR__.'/../public/api/finik-storage.php';
require_once __DIR__.'/../public/api/finik-inbox.php';

function check(bool $result, string $case): void {
  if (!$result) throw new RuntimeException('Finik test failed: '.$case);
}

check(openssl_pkey_get_public(FINIK_BETA_WEBHOOK_PUBLIC_KEY) !== false, 'published Finik Beta public key parses');
$providerKey = openssl_pkey_get_public(FINIK_PRODUCTION_WEBHOOK_PUBLIC_KEY);
check($providerKey !== false && openssl_pkey_get_details($providerKey)['bits'] === 2048, 'production verification key');
check(openssl_pkey_get_details($providerKey)['key'] !== openssl_pkey_get_details(openssl_pkey_get_public(FINIK_BETA_WEBHOOK_PUBLIC_KEY))['key'], 'distinct provider keys');
$id = finik_uuid();
check(finik_uuid_valid($id), 'UUID');
check(finik_minor(1.25) === 125 && finik_minor(1.255) === null && finik_minor('1') === null, 'minor units');
check(finik_checkout_url('https://qr.finik/test?id=123'), 'Finik hosted page');
check(finik_checkout_url('https://beta.qr.finik.kg/#test'), 'Finik Beta hosted page');
check(finik_checkout_url('https://qr.finik.kg/test?type=t'), 'Finik KG hosted page');
foreach (['https://qr.finik.kg.evil/test', 'https://beta.qr.finik.kg.evil/test', 'https://beta.qr.finik.kg@evil/test', 'https://qr.finik.evil/test', 'https://qr.finik@evil/test', "https://qr.finik/a\nb", 'http://qr.finik/test'] as $url) {
  check(!finik_checkout_url($url), 'unsafe checkout URL');
}

$probe = ['id' => $id, 'account_id' => finik_uuid(), 'amount_minor' => 100, 'expires_at' => '2026-12-08 14:00:00'];
$production = finik_payload($probe, ['mode' => 'production_probe', 'origin' => 'https://bosh.example']);
$beta = finik_payload($probe, ['mode' => 'beta', 'origin' => 'https://bosh.example']);
check($production->Amount === 1 && $production->Data->accountId === $probe['account_id'], 'fixed probe amount and account');
check($production->RedirectUrl === 'https://bosh.example/finik-production-probe.php', 'probe returns to admin page');
check($beta->RedirectUrl === 'https://bosh.example/finik-payment.php?id='.$id, 'beta return stays on payment page');

check(finik_error_hint('{"ErrorMessage":"Account status must be Enabled"}') === 'Finik требует статус счёта Enabled.', 'recognize required account status');
check(finik_error_hint('{"message":"unexpected secret payload"}') === 'Finik вернул ошибку. Подробности уточняются по ID запроса.', 'never surface raw provider payload');
check(finik_probe_hint('{"message":"Account abc123 does not belong to client 123456"}') === 'Finik: account … does not belong to client …', 'probe masks identifiers');
check(finik_probe_hint('{"message":"Private key https://example.com abcDEF123"}') === 'Finik: private key …', 'probe masks URLs and opaque data');
check(finik_error_hint('<html>gateway error</html>') === null, 'ignore non-JSON gateway payload');

$hostname = 'bosh.example';
$headers = ['Host' => $hostname, 'x-api-timestamp' => '123', 'Content-Type' => 'application/json'];
$body = json_decode('{"status":"SUCCESS","fields":{"paymentId":"example","amount":1},"amount":1.0}');
$expected = "post\n/api/finik-webhook.php\nhost:bosh.example&x-api-timestamp:123\n"
  .'{"amount":1,"fields":{"paymentId":"example","amount":1},"status":"SUCCESS"}';
check(finik_signature_input(FINIK_WEBHOOK_PATH, $headers, $body) === $expected, 'canonical request and nested field order');
$mixedHeaders = $headers + ['X-API-TOKEN' => 'fixture', 'x-api-alpha' => 'first'];
$mixedBody = clone $body;
$mixedBody->StatusCode = 200;
$expectedMixed = "post\n/api/finik-webhook.php\nhost:bosh.example&x-api-token:fixture&x-api-alpha:first&x-api-timestamp:123\n"
  .'{"amount":1,"fields":{"paymentId":"example","amount":1},"status":"SUCCESS","StatusCode":200}';
check(finik_signature_input(FINIK_WEBHOOK_PATH, $mixedHeaders, $mixedBody) === $expectedMixed, 'SDK ordering with mixed header and body casing');

$query = 'z=hello+world&acl&next=%2Fstart&a=%25C3%25A9';
$expectedQuery = str_replace("\n{", "\na=%C3%A9&acl=&next=/start&z=hello%20world\n{", $expected);
check(finik_signature_input(FINIK_WEBHOOK_PATH, $headers, $body, 'POST', $query) === $expectedQuery, 'Finik query encoding and line placement');

$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
check($key !== false && openssl_sign($expected, $signature, $key, OPENSSL_ALGO_SHA256), 'RSA fixture');
$publicKeyFile = tempnam(sys_get_temp_dir(), 'finik-test-');
try {
  file_put_contents($publicKeyFile, openssl_pkey_get_details($key)['key']);
  $config = ['origin' => 'https://'.$hostname, 'webhook_key_path' => $publicKeyFile, 'account_id' => finik_uuid()];
  $headers['signature'] = base64_encode($signature);
  check(finik_verified_webhook($config, $headers, json_encode($body), file_get_contents($publicKeyFile)) instanceof stdClass, 'valid signature');
  check(openssl_sign($expectedQuery, $querySignature, $key, OPENSSL_ALGO_SHA256), 'signed query fixture');
  $headers['signature'] = base64_encode($querySignature);
  $publicKey = file_get_contents($publicKeyFile);
  check(finik_verified_webhook($config, $headers, json_encode($body), $publicKey, 'POST', FINIK_WEBHOOK_PATH, $query) instanceof stdClass, 'signed webhook with query');
  check(finik_verified_webhook($config, $headers, json_encode($body), $publicKey, 'POST', FINIK_WEBHOOK_PATH, $query.'&new=1') === null, 'tampered query fails signature');
  $headers['signature'] = base64_encode($signature);
  check(openssl_sign($expectedMixed, $mixedSignature, $key, OPENSSL_ALGO_SHA256), 'mixed-case signed fixture');
  $mixedHeaders['Signature'] = base64_encode($mixedSignature);
  check(finik_verified_webhook($config, $mixedHeaders, json_encode($mixedBody), $publicKey) instanceof stdClass, 'verify webhook with original header casing');
  $body->amount = 100;
  check(finik_verified_webhook($config, $headers, json_encode($body), file_get_contents($publicKeyFile)) === null, 'tampered amount');
  $headers['Host'] = 'other.example';
  check(finik_verified_webhook($config, $headers, json_encode($body), file_get_contents($publicKeyFile)) === null, 'incorrect host');
} finally {
  unlink($publicKeyFile);
}

$inbox = sys_get_temp_dir().'/finik-inbox-'.bin2hex(random_bytes(8));
mkdir($inbox, 0700);
try {
  $notification = json_decode('{"id":"op-1","status":"SUCCEEDED","amount":1,"fields":{"paymentId":"example","privateField":"discard"}}');
  finik_inbox_save($inbox, $notification);
  finik_inbox_save($inbox, $notification);
  $pending = finik_inbox_pending($inbox);
  check(count($pending) === 1, 'duplicate deliveries share one pending entry');
  $queued = json_decode(file_get_contents($pending[0]));
  check($queued->id === 'op-1' && $queued->fields->paymentId === 'example', 'queued notification preserves payment identity');
  check(!isset($queued->fields->privateField), 'queue excludes unused webhook fields');
  for ($i = 2; $i <= 51; $i++) {
    $notification->id = 'op-'.$i;
    finik_inbox_save($inbox, $notification);
  }
  $allEntries = glob($inbox.'/*.json');
  check(count($allEntries) === 51, 'inbox batch fixture');
  check(finik_inbox_pending($inbox) === array_slice($allEntries, 0, 50), 'select the first 50 entries');

} finally {
  foreach (glob($inbox.'/*.json') ?: [] as $file) unlink($file);
  rmdir($inbox);
}

check(!finik_environment_url('https://beta.qr.finik.kg/#test', 'production'), 'live rejects sandbox QR');
check(finik_environment_url('https://qr.finik.kg/#test', 'production'), 'production QR');
check(!finik_checkout_enabled(['mode'=>'production']), 'production closed by default');
check(finik_environment_url('https://qr.finik/test', 'production'), 'documented live QR');
$livePayload = finik_payload($probe, ['mode'=>'production','origin'=>'https://tesla.bosh.kg']);
check($livePayload->RedirectUrl === 'https://tesla.bosh.kg/finik-payment.php?id='.$id, 'live return');
$dsn = getenv('FINIK_TEST_DSN');
if ($dsn) {
  // Use a fresh test database. The test creates the Finik tables and writes synthetic payments.
  $db = new PDO($dsn, 'root', (string)getenv('FINIK_TEST_DB_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);
  $db->exec(file_get_contents(__DIR__.'/../database/027_finik_payments.sql'));
  $db->exec(file_get_contents(__DIR__.'/../database/031_subscription_access.sql'));
  $db->exec(file_get_contents(__DIR__.'/../database/040_finik_production.sql'));
  $secondId = finik_uuid();
  $insert = $db->prepare("INSERT INTO finik_payments
    (id,owner_id,environment,item_type,item_ref,item_name,amount_minor,account_id,expires_at)
    VALUES (?,1,'beta','test','test','Test',100,?,UTC_TIMESTAMP() + INTERVAL 15 MINUTE)");
  foreach ([$id, $secondId] as $rowId) $insert->execute([$rowId, $config['account_id']]);
  $body = (object)[
    'id' => 'operation-'.$id,
    'fields' => (object)['paymentId' => $id],
    'status' => 'SUCCEEDED',
    'amount' => 2,
    'data' => (object)['accountId' => $config['account_id']],
  ];
  check(finik_confirm($db, $body, $config) === 422, 'amount mismatch');
  check(finik_payment($db, $id)['status'] === 'creating', 'invalid webhook leaves status unchanged');
  $body->amount = 1;
  check(finik_confirm($db, $body, $config) === 200, 'payment confirmed');
  check(finik_confirm($db, $body, $config) === 200, 'webhook replay acknowledged');
  $body->fields->paymentId = $secondId;
  check(finik_confirm($db, $body, $config) === 409, 'operation cannot pay two orders');
  check(finik_payment($db, $secondId)['status'] === 'creating', 'conflicting operation leaves order unpaid');
  $count = $db->prepare("SELECT COUNT(*) FROM finik_payment_events WHERE payment_id=? AND event_name='payment_confirmed'");
  $count->execute([$id]);
  check((int)$count->fetchColumn() === 1, 'exactly one confirmation event');
  $db->prepare("UPDATE finik_payments SET owner_id=2, item_type='service', item_ref='finik-beta-service' WHERE id=?")
    ->execute([$secondId]);
  $body->id = 'operation-'.$secondId;
  check(finik_confirm($db, $body, $config) === 200, 'assigned test service confirmed');
  check(finik_confirm($db, $body, $config) === 200, 'assigned service replay acknowledged');
  $service = finik_payment($db, $secondId);
  check((int)$service['owner_id'] === 2 && $service['status'] === 'paid', 'assigned user has a paid service');
  $count->execute([$secondId]);
  check((int)$count->fetchColumn() === 1, 'assigned service has exactly one confirmation');
  $db->exec(file_get_contents(__DIR__.'/../database/029_finik_pilot_service.sql'));
  $db->exec(file_get_contents(__DIR__.'/../database/030_paid_service_visibility.sql'));
  check(!finik_pilot_service_offered($db, 2), 'paid services are hidden by default');
  $db->exec('UPDATE paid_service_settings SET public_visible=1 WHERE id=1');
  check(finik_pilot_service_offered($db, 2), 'public switch offers paid services to any account');
  $db->exec('UPDATE paid_service_settings SET public_visible=0 WHERE id=1');
  $db->exec('INSERT INTO finik_pilot_service_users (owner_id) VALUES (2)');
  check(finik_pilot_service_offered($db, 2) && !finik_pilot_service_offered($db, 1), 'pilot restricted to assigned account');
  $pilotId = finik_uuid();
  $insert->execute([$pilotId, $config['account_id']]);
  $db->prepare("UPDATE finik_payments SET owner_id=2, item_type='service', item_ref=?, amount_minor=? WHERE id=?")
    ->execute([FINIK_PILOT_SERVICE, FINIK_PILOT_SERVICE_AMOUNT, $pilotId]);
  $body->id = 'operation-'.$pilotId;
  $body->fields->paymentId = $pilotId;
  check(finik_confirm($db, $body, $config) === 422, 'one som cannot activate radar');
  $body->amount = 100;
  check(finik_confirm($db, $body, $config) === 200, '100-som radar payment confirmed');
  require_once __DIR__.'/../public/api/connector-alerts.php';
  check(ev_connector_alert_plan($db, 2) === ['maxActive'=>10, 'durationMinutes'=>120], 'paid user gets ten 120-minute station alerts');
  check(ev_connector_alert_plan($db, 1) === ['maxActive'=>3, 'durationMinutes'=>30], 'free user gets three 30-minute station alert');
  check(finik_pilot_service_payment($db, 2)['status'] === 'paid', 'pilot active for its owner');
  check(finik_pilot_service_payment($db, 1) === null, 'pilot payment isolated by account');
  check(finik_create_test($db, 2, finik_uuid(), $config, false, true) === $pilotId, 'active service cannot be purchased again');
  check(abs((int)finik_pilot_service_payment($db, 2)['access_expires'] - time() - 30*86400) < 5, 'radar lasts 30 days from confirmation');
  $paidAt = finik_payment($db, $pilotId)['paid_at'];
  $accessExpires = (int)finik_pilot_service_payment($db, 2)['access_expires'];
  finik_set_subscription_paused($db, $pilotId, true);
  check(ev_connector_alert_plan($db, 2) === EV_CONNECTOR_ALERT_FREE_PLAN, 'paused access uses the free plan');
  check(finik_create_test($db, 2, finik_uuid(), $config, false, true) === $pilotId, 'paused access does not issue a new invoice');
  finik_set_subscription_paused($db, $pilotId, false);
  check(ev_connector_alert_plan($db, 2) === EV_CONNECTOR_ALERT_RADAR_PLAN, 'resumed access restores radar');
  check(finik_payment($db, $pilotId)['paid_at'] === $paidAt
    && (int)finik_pilot_service_payment($db, 2)['access_expires'] === $accessExpires, 'toggle preserves both dates');
  $db->prepare("UPDATE finik_payments SET paid_at=UTC_TIMESTAMP()-INTERVAL 30 DAY WHERE id=?")->execute([$pilotId]);
  check(finik_pilot_service_payment($db, 2) === null, 'radar can be renewed after expiry');
  check(ev_connector_alert_plan($db, 2) === EV_CONNECTOR_ALERT_FREE_PLAN, 'expired radar returns to the free plan');
  $db->prepare("UPDATE finik_payments SET environment='production',status='awaiting',operation_id=NULL,paid_at=NULL WHERE id=?")->execute([$pilotId]);
  $live = ['mode'=>'production'] + $config;
  check(finik_confirm($db, $body, $config) === 422, 'beta cannot confirm production');
  check(finik_confirm($db, $body, $live) === 422, 'untagged inbox entry cannot confirm production');
  $body->verifiedEnvironment = 'production';
  $body->amount = 1;
  check(finik_confirm($db, $body, $live) === 422, 'live amount mismatch');
  $body->amount = 100;
  check(finik_confirm($db, $body, $live) === 200, 'live confirmation');
  check(finik_confirm($db, $body, $live) === 200, 'live replay');
  check(finik_pilot_service_payment($db, 2) === null, 'beta isolates live subscription');
  putenv('FINIK_PRODUCTION_CONFIG=/missing/production.json');
  check(finik_config() === null, 'missing live config never falls back');
  check(finik_pilot_service_payment($db, 2)['status'] === 'paid', 'live access while checkout paused');
  check(ev_connector_alert_plan($db, 2) === EV_CONNECTOR_ALERT_RADAR_PLAN, 'production access grants radar while checkout paused');
  putenv('FINIK_PRODUCTION_CONFIG');
  echo "Finik database checks passed\n";
}
echo "Finik protocol checks passed\n";
