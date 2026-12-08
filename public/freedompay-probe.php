<?php
declare(strict_types=1);
require_once __DIR__.'/api/root-access.php';
require_once __DIR__.'/api/freedompay.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");

ev_session();
$user = ev_user();
if (!ev_root_access($user)) ev_response($user ? 403 : 401, ['error' => 'admin_required']);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
  header('Allow: GET, POST');
  ev_response(405, ['error' => 'method_not_allowed']);
}

$key = null;
$settingsError = false;
try {
  $key = freedompay_acceptance_key();
} catch (Throwable $exception) {
  $settingsError = true;
}

$result = $_SESSION['freedompay_probe_result'] ?? null;
$active = $result && $result['expires'] > time();
if ($method === 'POST') {
  ev_csrf($_POST);
  if ($key === null) ev_response(503, ['error' => 'probe_disabled']);
  $nonce = $_POST['nonce'] ?? null;
  $expected = $_SESSION['freedompay_probe_nonce'] ?? '';
  if ($active || $expected === '' || !is_string($nonce) || !hash_equals($expected, $nonce)) {
    ev_response(409, ['error' => 'probe_form_expired']);
  }

  unset($_SESSION['freedompay_probe_nonce']);
  $order = 'fp-probe-'.bin2hex(random_bytes(12));
  $result = ['order' => $order, 'expires' => time() + FREEDOMPAY_PROBE_LIFETIME];
  try {
    $result += freedompay_probe_checkout($key, $order);
  } catch (Throwable $exception) {
    $result['error_code'] = 'unavailable';
  }
  $_SESSION['freedompay_probe_result'] = $result;
  header('Location: '.FREEDOMPAY_PROBE_PATH, true, 303);
  exit;
}
if ($key !== null && !$active) $_SESSION['freedompay_probe_nonce'] ??= bin2hex(random_bytes(32));
$esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Проверка Freedom Pay KG · Bosh Charge</title>
  <link rel="stylesheet" href="/finik-payment.css">
</head>
<body>
<main>
  <p class="brand">Bosh Charge</p>
  <h1>Проверка Freedom Pay KG</h1>
  <p>Магазин Bosh Charger №541650. Создайте платёжную ссылку на 1 сом в боевом режиме и откройте её, чтобы проверить наличие ELQR. Для этой проверки достаточно увидеть QR на платёжной странице.</p>
  <?php if ($settingsError): ?>
    <p role="alert">Проверьте файл ключа для приёма платежей и права доступа.</p>
  <?php elseif ($key === null): ?>
    <p>Добавьте ключ для приёма платежей в конфигурацию сервера.</p>
  <?php elseif (!$active): ?>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= $esc($_SESSION['csrf']) ?>">
      <input type="hidden" name="nonce" value="<?= $esc($_SESSION['freedompay_probe_nonce']) ?>">
      <button type="submit">Создать боевую ссылку на 1 сом</button>
    </form>
  <?php endif; ?>
  <?php if ($result): ?>
    <p>Номер запроса: <?= $esc($result['order']) ?></p>
    <?php if (isset($result['payment_id'])): ?>
      <p>ID платежа Freedom Pay: <?= $esc($result['payment_id']) ?></p>
      <?php if ($key !== null && $active): ?>
        <a class="primary" href="<?= $esc($result['checkout_url']) ?>">Открыть Freedom Pay</a>
      <?php endif; ?>
    <?php elseif (ctype_digit($result['error_code'] ?? '')): ?>
      <p role="alert">Код ошибки Freedom Pay: <?= $esc($result['error_code']) ?></p>
    <?php else: ?>
      <p role="alert">Сервер не получил подтверждённую платёжную ссылку.</p>
    <?php endif; ?>
  <?php endif; ?>
  <a href="/root?page=finances">К разделу «Финансы»</a>
</main>
</body>
</html>
