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

ev_session();
$user = ev_user();
if (!ev_root_access($user)) ev_response($user ? 403 : 401, ['error' => 'admin_required']);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
  header('Allow: GET, POST');
  ev_response(405, ['error' => 'method_not_allowed']);
}

$esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$error = '';
$config = null;
try {
  $config = finik_config(true);
} catch (Throwable $exception) {
  $error = 'Проверьте приватные настройки production.';
}

$result = $_SESSION['finik_production_probe'] ?? null;
$active = $result && $result['expires'] > time();
if ($method === 'POST') {
  ev_csrf($_POST);
  if (!$config) ev_response(503, ['error' => 'production_probe_disabled']);
  if ($active) ev_response(409, ['error' => 'probe_already_created']);
  if (($_POST['confirm'] ?? null) !== 'no_payment') ev_response(400, ['error' => 'confirmation_required']);

  $nonce = $_POST['nonce'] ?? null;
  if (!is_string($nonce) || !hash_equals($_SESSION['finik_probe_nonce'] ?? '', $nonce) || $nonce === '') {
    ev_response(409, ['error' => 'probe_form_expired']);
  }
  $accountId = $_POST['account_id'] ?? $config['account_id'];
  $paymentId = $_POST['payment_id'] ?? '';
  if (!finik_uuid_valid($accountId) || ($paymentId !== '' && !finik_uuid_valid($paymentId))) {
    ev_response(400, ['error' => 'invalid_probe_id']);
  }
  unset($_SESSION['finik_probe_nonce']);
  $id = $paymentId === '' ? finik_uuid() : $paymentId;
  $expires = time() + 120;
  $probe = [
    'id' => $id,
    'amount_minor' => 100,
    'account_id' => $accountId,
    'expires_at' => gmdate('Y-m-d H:i:s', $expires),
  ];
  try {
    [$url, $http, $diagnostic] = finik_request_checkout($probe, $config);
  } catch (Throwable $exception) {
    $url = $http = null;
    $diagnostic = ['error_hint' => 'Сервер не смог подготовить запрос Finik.'];
  }
  $_SESSION['finik_production_probe'] = [
    'id' => $id, 'account_id' => $accountId, 'expires' => $expires, 'url' => $url, 'http' => $http,
    'diagnostic' => $diagnostic,
  ];
  error_log(sprintf('Finik production QR probe %s: HTTP %s, checkout %s', $id, $http ?? '-', $url ? 'ready' : 'unavailable'));
  header('Location: '.FINIK_PROBE_PATH, true, 303);
  exit;
}
if ($config && !$active) $_SESSION['finik_probe_nonce'] ??= bin2hex(random_bytes(32));
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Проверка Finik Production · Bosh Charge</title>
  <link rel="stylesheet" href="/finik-payment.css">
</head>
<body>
<main>
  <p class="brand">Bosh Charge</p>
  <h1>Проверка боевого ELQR</h1>
  <p>Проверка создаёт платёж на 1 сом со сроком действия 2 минуты. Откройте страницу Finik, чтобы увидеть QR. Не сканируйте и не оплачивайте его.</p>
  <?php if ($error): ?><p role="alert"><?= $esc($error) ?></p><?php endif; ?>
  <?php if (!$config): ?>
    <p>Режим проверки выключен.</p>
  <?php elseif (!$active): ?>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= $esc($_SESSION['csrf']) ?>">
      <input type="hidden" name="nonce" value="<?= $esc($_SESSION['finik_probe_nonce']) ?>">
      <p><label>ID счёта Finik <input name="account_id" value="<?= $esc($config['account_id']) ?>" maxlength="36" required autocomplete="off" spellcheck="false"></label></p>
      <p><label>PaymentId <input name="payment_id" placeholder="Создаётся автоматически" maxlength="36" autocomplete="off" spellcheck="false"></label></p>
      <label><input type="checkbox" name="confirm" value="no_payment" required> Проверяю только отображение QR</label>
      <p><button type="submit">Создать QR на 1 сом</button></p>
    </form>
  <?php endif; ?>
  <?php if ($result): ?>
    <dl>
      <dt>Номер запроса</dt><dd><?= $esc($result['id']) ?></dd>
      <?php if (isset($result['account_id'])): ?>
        <dt>ID счёта Finik</dt><dd><?= $esc($result['account_id']) ?></dd>
      <?php endif; ?>
      <dt>HTTP Finik</dt><dd><?= $esc((string)($result['http'] ?? 'Нет ответа')) ?></dd>
      <?php if (!empty($result['diagnostic']['request_id'])): ?>
        <dt>ID запроса шлюза Finik</dt><dd><?= $esc($result['diagnostic']['request_id']) ?></dd>
      <?php endif; ?>
      <?php if (!empty($result['diagnostic']['error_hint'])): ?>
        <dt>Диагностика</dt><dd><?= $esc($result['diagnostic']['error_hint']) ?></dd>
      <?php endif; ?>
      <dt>Результат</dt><dd><?= $result['url'] ? 'Платёжная ссылка получена' : 'Платёжная ссылка не получена' ?></dd>
    </dl>
    <?php if ($config && $active && $result['url'] && finik_checkout_url($result['url'])): ?>
      <a class="primary" href="<?= $esc($result['url']) ?>">Открыть страницу ELQR</a>
    <?php endif; ?>
  <?php endif; ?>
  <a href="/root?page=finances&amp;tab=finik">К разделу Finik</a>
</main>
</body>
</html>
