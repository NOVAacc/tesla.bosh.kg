<?php
declare(strict_types=1);
require_once __DIR__.'/api/root-access.php';
require_once __DIR__.'/api/finik-storage.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$esc = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$payment = null;
$checkoutUrl = null;
$error = '';
try {
  ev_session();
  $user = ev_user();
  if (!ev_root_access($user)) {
    http_response_code($user ? 403 : 401);
    $error = $user ? 'Доступ закрыт.' : 'Войдите в аккаунт администратора в этом браузере.';
  } elseif ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    http_response_code(405);
    $error = 'Этот способ запроса недоступен.';
  } elseif ($method === 'POST') {
    ev_csrf($_POST);
    $id = $_POST['id'] ?? null;
    $config = finik_config();
    if (!$config || !finik_uuid_valid($id)) {
      http_response_code($config ? 400 : 503);
      $error = $config ? 'Некорректный номер платежа.' : 'Тестовый режим Finik выключен.';
    } else {
      session_write_close();
      finik_create_test(ev_db(), (int)$user['id'], $id, $config);
      header('Location: '.FINIK_CHECKOUT_PATH.'?id='.$id, true, 303);
      exit;
    }
  } else {
    $id = $_GET['id'] ?? null;
    $payment = finik_uuid_valid($id) ? finik_payment(ev_db(), $id) : null;
    if (!$payment || (int)$payment['owner_id'] !== (int)$user['id']) {
      $payment = null;
      http_response_code(404);
      $error = 'Платёж не найден.';
    } elseif ($payment['status'] === 'awaiting' && strtotime($payment['expires_at'].' UTC') > time()
        && finik_checkout_url((string)$payment['checkout_url']) && finik_config() !== null) {
      $checkoutUrl = $payment['checkout_url'];
    }
  }
} catch (Throwable $exception) {
  error_log('Finik beta payment page failed');
  http_response_code(503);
  $error = 'Не удалось загрузить платёж. Попробуйте обновить страницу.';
}
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Тестовая оплата · Bosh Charge</title>
  <link rel="stylesheet" href="/finik-payment.css">
</head>
<body>
  <main>
    <p class="brand">Bosh Charge</p>
    <h1>Тестовая оплата</h1>
    <?php if ($error): ?>
      <p role="alert"><?= $esc($error) ?></p>
      <a href="/account.html">Открыть кабинет</a>
    <?php elseif ($payment): ?>
      <p class="amount"><?= number_format((int)$payment['amount_minor'] / 100, 2, ',', ' ') ?> сом</p>
      <dl>
        <dt>Статус</dt><dd role="status"><?= $esc(finik_display_status($payment)) ?></dd>
        <dt>Номер платежа</dt><dd><?= $esc($payment['id']) ?></dd>
      </dl>
      <?php if ($checkoutUrl): ?>
        <p>Откройте страницу Finik Beta, чтобы проверить оплату по ELQR.</p>
        <a class="primary" href="<?= $esc($checkoutUrl) ?>">Открыть ELQR</a>
      <?php endif; ?>
      <?php if ($payment['status'] !== 'paid'): ?>
        <a class="action" href="?id=<?= $esc($payment['id']) ?>">Проверить статус</a>
      <?php endif; ?>
      <a href="/root?page=finances&amp;tab=finik">К тестовым платежам</a>
    <?php endif; ?>
  </main>
</body>
</html>
