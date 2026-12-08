<?php
declare(strict_types=1);
require_once __DIR__.'/../public/api/freedompay.php';

function check(bool $condition, string $case): void {
  if (!$condition) throw new RuntimeException('Freedom Pay test failed: '.$case);
}

$fields = ['pg_order_id' => '23', 'pg_amount' => '25', 'pg_sig' => 'old', 'pg_salt' => 'salt'];
check(freedompay_signature('init_payment.php', $fields, 'key') === md5('init_payment.php;25;23;salt;key'), 'signature field order');

$db = new PDO((string)getenv('FINIK_TEST_DSN'), 'root', (string)getenv('FINIK_TEST_DB_PASSWORD'), [
  PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
  PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('CREATE TABLE users (id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
$db->exec(file_get_contents(__DIR__.'/../database/028_freedompay_payments.sql'));
$db->exec('INSERT INTO users VALUES (1), (2)');
$first = str_repeat('a', 32);
$second = str_repeat('b', 32);
$insert = $db->prepare("INSERT INTO freedompay_payments (id, owner_id, amount_minor, currency, created_at, expires_at)
  VALUES (?, ?, 100, 'KGS', UTC_TIMESTAMP(), UTC_TIMESTAMP())");
$insert->execute([$first, 1]);
$insert->execute([$second, 2]);
$fields = [
  'pg_order_id' => $first, 'pg_payment_id' => '123', 'pg_amount' => '1.01',
  'pg_currency' => 'KGS', 'pg_result' => '1',
];
check(freedompay_record_result($db, $fields) === 'error', 'incorrect amount');
$fields['pg_amount'] = '1.00';
check(freedompay_record_result($db, array_replace($fields, ['pg_currency' => 'KZT'])) === 'error', 'incorrect currency');
check(freedompay_record_result($db, array_replace($fields, ['pg_testing_mode' => '1'])) === 'error', 'test callback on live payment');
check(freedompay_record_result($db, array_replace($fields, ['pg_captured' => '0'])) === 'ok', 'authorization without capture');
$query = $db->prepare('SELECT owner_id, status, paid_at FROM freedompay_payments WHERE id=?');
$query->execute([$first]);
check($query->fetch()['status'] === 'pending', 'uncaptured payment remains pending');
check(freedompay_record_result($db, $fields) === 'ok', 'successful payment');
$query->execute([$first]);
$paid = $query->fetch();
check($paid['status'] === 'paid' && (int)$paid['owner_id'] === 1 && $paid['paid_at'] !== null, 'payment stays linked to the initiating user');
check(freedompay_record_result($db, $fields) === 'ok', 'duplicate successful callback');
check(freedompay_record_result($db, array_replace($fields, ['pg_result' => '0'])) === 'ok', 'late failure callback');
$query->execute([$first]);
check($query->fetch() === $paid, 'successful payment remains unchanged');
check(freedompay_record_result($db, array_replace($fields, ['pg_order_id' => $second])) === 'error', 'gateway payment cannot be reused');
$query->execute([$second]);
check($query->fetch()['status'] === 'creating', 'second user payment unchanged');
