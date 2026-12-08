<?php
declare(strict_types=1);
require_once __DIR__.'/api/account-bootstrap.php';
require_once __DIR__.'/api/freedompay.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");

ev_session();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
  header('Allow: GET, POST');
  ev_response(405, ['error' => 'method_not_allowed']);
}
$user = ev_user();
if (!$user) {
  header('Location: /account.html', true, 303);
  exit;
}
$key = null;
$payment = null;
$unavailable = false;
try {
  $key = freedompay_acceptance_key();
  $db = ev_db();
  $owner = (int)$user['id'];
  if ($method === 'POST') {
    ev_csrf($_POST);
    if ($key === null) ev_response(503, ['error' => 'service_unavailable']);
    $id = $_POST['id'] ?? '';
    $expected = $_SESSION['freedompay_service_id'] ?? '';
    if (!is_string($id) || $expected === '' || !hash_equals($expected, $id)) {
      ev_response(409, ['error' => 'payment_form_expired']);
    }
    unset($_SESSION['freedompay_service_id']);
    $insert = $db->prepare("INSERT INTO freedompay_payments
      (id, owner_id, amount_minor, currency, created_at, expires_at)
      VALUES (?, ?, ?, 'KGS', UTC_TIMESTAMP(), TIMESTAMPADD(SECOND, ?, UTC_TIMESTAMP()))");
    $insert->execute([$id, $owner, FREEDOMPAY_TEST_AMOUNT_MINOR, FREEDOMPAY_LIFETIME]);
    $returnPath = FREEDOMPAY_PAYMENT_PATH.'?id='.$id;
    try {
      $reply = freedompay_checkout($key, $id, 'Bosh Charge — тестовая услуга', $returnPath, FREEDOMPAY_RESULT_PATH);
      if (isset($reply['payment_id'])) {
        $update = $db->prepare("UPDATE freedompay_payments SET
          status=IF(status IN ('creating','uncertain'),'pending',status), provider_id=?, checkout_url=?
          WHERE id=? AND (provider_id IS NULL OR provider_id=?)");
        $update->execute([$reply['payment_id'], $reply['checkout_url'], $id, $reply['payment_id']]);
      } else {
        $db->prepare("UPDATE freedompay_payments SET status='failed' WHERE id=? AND status='creating'")->execute([$id]);
      }
    } catch (Throwable $error) {
      $db->prepare("UPDATE freedompay_payments SET status='uncertain' WHERE id=? AND status='creating'")->execute([$id]);
      error_log('Freedom Pay checkout creation could not be confirmed');
    }
    header('Location: '.$returnPath, true, 303);
    exit;
  }

  $id = $_GET['id'] ?? null;
  if ($id !== null && (!is_string($id) || !preg_match('/^[0-9a-f]{32}$/D', $id))) {
    ev_response(404, ['error' => 'payment_not_found']);
  }
  $query = $db->prepare("SELECT id, status, checkout_url, expires_at > UTC_TIMESTAMP() AS active
    FROM freedompay_payments WHERE owner_id=?".($id === null ? ' ORDER BY created_at DESC, id DESC LIMIT 1' : ' AND id=?'));
  $query->execute($id === null ? [$owner] : [$owner, $id]);
  $payment = $query->fetch();
  if ($id !== null && !$payment) ev_response(404, ['error' => 'payment_not_found']);
  if ($key !== null) $_SESSION['freedompay_service_id'] ??= bin2hex(random_bytes(16));
} catch (Throwable $error) {
  http_response_code(503);
  $unavailable = true;
  error_log('Freedom Pay payment page is unavailable');
}
$esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$waiting = $payment && $payment['active'] && in_array($payment['status'], ['creating', 'pending', 'uncertain'], true);
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Тестовая услуга · Bosh Charge</title>
  <link rel="stylesheet" href="/finik-payment.css">
</head>
<body>
<main>
  <p class="brand">Bosh Charge</p>
  <h1>Тестовая услуга</h1>
  <p class="amount">1 сом</p>
  <?php if ($payment): ?>
    <p>Номер платежа: <?= $esc($payment['id']) ?></p>
    <p role="status"><?= match ($payment['status']) {
      'paid' => 'Оплата подтверждена.',
      'failed' => 'Платёж не прошёл.',
      default => $payment['active'] ? 'Ожидаем подтверждение оплаты от Freedom Pay.' : 'Срок ссылки истёк. Если вы уже оплатили, обновите статус позже.',
    } ?></p>
    <?php if ($waiting && $payment['checkout_url']): ?>
      <p><a class="primary" href="<?= $esc($payment['checkout_url']) ?>">Перейти к оплате</a></p>
    <?php endif; ?>
    <?php if (!in_array($payment['status'], ['paid', 'failed'], true)): ?>
      <p><a href="<?= FREEDOMPAY_PAYMENT_PATH ?>?id=<?= $esc($payment['id']) ?>">Обновить статус</a></p>
    <?php endif; ?>
  <?php endif; ?>
  <?php if ($unavailable || $key === null): ?>
    <p role="alert">Оплата временно недоступна.</p>
  <?php elseif (!$waiting && (!isset($_GET['id']) || ($payment && $payment['status'] === 'failed'))): ?>
    <p>При оплате спишется 1 сом. Результат появится в этом кабинете.</p>
    <form method="post" action="<?= FREEDOMPAY_PAYMENT_PATH ?>">
      <input type="hidden" name="csrf" value="<?= $esc($_SESSION['csrf']) ?>">
      <input type="hidden" name="id" value="<?= $esc($_SESSION['freedompay_service_id']) ?>">
      <button type="submit">Создать платёж на 1 сом</button>
    </form>
  <?php endif; ?>
  <a href="/account.html">Вернуться в кабинет</a>
</main>
</body>
</html>
