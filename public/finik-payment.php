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
$isAdmin = false;
$action = $_POST['finik_action'] ?? '';
$isPurchase = $action === 'buy_pilot_service';
try {
  ev_session();
  $user = ev_user();
  $isAdmin = ev_root_access($user);
  if (!$user || ($method === 'POST' && !$isAdmin && !$isPurchase)) {
    http_response_code($user ? 403 : 401);
    $error = $user ? 'Доступ закрыт.' : 'Войдите в аккаунт Bosh Charge и снова откройте ссылку на счёт.';
  } elseif ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    http_response_code(405);
    $error = 'Этот способ запроса недоступен.';
  } elseif ($method === 'POST') {
    ev_csrf($_POST);
    $id = $isPurchase ? finik_uuid() : ($_POST['id'] ?? null);
    $config = finik_config();
    if ($action === 'paid_service_visibility') {
      $visibility = $_POST['show_paid_services'] ?? '0';
      if (!in_array($visibility, ['0', '1'], true)) {
        http_response_code(422);
        $error = 'Выберите режим показа платных услуг.';
      } else {
        ev_db()->prepare('UPDATE paid_service_settings SET public_visible=? WHERE id=1')->execute([(int)$visibility]);
        header('Location: /root?page=finances&tab=finik&visibility_saved=1', true, 303);
        exit;
      }
    } elseif (in_array($action, ['assign_pilot_service', 'assign_pilot_self'], true)) {
      $db = ev_db();
      $owner = (int)$user['id'];
      if ($action === 'assign_pilot_service') {
        $email = $_POST['owner_email'] ?? '';
        $lookup = $db->prepare('SELECT id FROM users WHERE email=?');
        $lookup->execute([is_string($email) ? trim($email) : '']);
        $owner = (int)$lookup->fetchColumn();
      }
      if (!$owner) {
        http_response_code(404);
        $error = 'Пользователь с таким email не найден.';
      } else {
        $db->prepare('INSERT INTO finik_pilot_service_users (owner_id) VALUES (?) ON DUPLICATE KEY UPDATE owner_id=owner_id')
          ->execute([$owner]);
        header('Location: /root?page=finances&tab=finik&pilot_assigned=1', true, 303);
        exit;
      }
    } elseif ($isPurchase && !finik_pilot_service_offered(ev_db(), (int)$user['id'])) {
      http_response_code(403);
      $error = 'Услуга недоступна для этого аккаунта.';
    } elseif (!finik_checkout_enabled($config) || (!$isPurchase && $config['mode'] !== 'beta') || !finik_uuid_valid($id)) {
      http_response_code($config ? 400 : 503);
      $error = 'Проверьте номер счёта и доступность оплаты.';
    } else {
      $db = ev_db();
      $owner = (int)$user['id'];
      $email = $isPurchase ? '' : ($_POST['owner_email'] ?? '');
      if (!is_string($email) || ($email !== '' && !filter_var(trim($email), FILTER_VALIDATE_EMAIL))) {
        http_response_code(400);
        $error = 'Введите корректный email пользователя.';
      } else {
        $email = trim($email);
        if ($email !== '') {
          $lookup = $db->prepare('SELECT id FROM users WHERE email=?');
          $lookup->execute([$email]);
          $owner = (int)$lookup->fetchColumn();
        }
        if (!$owner) {
          http_response_code(404);
          $error = 'Пользователь с таким email не найден.';
        } else {
          session_write_close();
          $id = finik_create_test($db, $owner, $id, $config, $email !== '', $isPurchase);
          header('Location: '.FINIK_CHECKOUT_PATH.'?id='.$id, true, 303);
          exit;
        }
      }
    }
  } else {
    $id = $_GET['id'] ?? null;
    $payment = finik_uuid_valid($id) ? finik_payment(ev_db(), $id) : null;
    $ownsPayment = $payment && (int)$payment['owner_id'] === (int)$user['id'];
    if (!$payment || (!$isAdmin && (!$ownsPayment || !in_array($payment['item_ref'], ['finik-beta-service', FINIK_LEGACY_PILOT_SERVICE, FINIK_PILOT_SERVICE], true)))) {
      $payment = null;
      http_response_code(404);
      $error = 'Платёж не найден.';
    } elseif ($ownsPayment && $payment['status'] === 'awaiting' && strtotime($payment['expires_at'].' UTC') > time()
        && ($payment['item_ref'] !== FINIK_PILOT_SERVICE || finik_pilot_service_offered(ev_db(), (int)$user['id']))
        && $payment['environment'] === finik_environment() && finik_checkout_enabled($settings = finik_config())
        && $settings['account_id'] === $payment['account_id'] && finik_environment_url((string)$payment['checkout_url'], $settings['mode'])) {
      $checkoutUrl = $payment['checkout_url'];
    }
  }
} catch (Throwable $exception) {
  error_log('Finik payment page failed');
  http_response_code(503);
  $error = 'Не удалось загрузить платёж. Попробуйте обновить страницу.';
}
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Оплата · Bosh Charge</title><link rel="icon" type="image/png" sizes="192x192" href="/icons/icon-192.png?v=bc2">
  <link rel="stylesheet" href="/finik-payment.css">
</head>
<body>
  <main>
    <p class="brand">Bosh Charge</p>
    <h1><?= $esc($payment['item_name'] ?? 'Оплата Bosh Charge') ?></h1>
    <?php if ($error): ?>
      <p role="alert"><?= $esc($error) ?></p>
      <a href="/account.html">Открыть кабинет</a>
    <?php elseif ($payment): ?>
      <p class="amount"><?= number_format((int)$payment['amount_minor'] / 100, 2, ',', ' ') ?> сом</p>
      <dl>
        <dt>Статус</dt><dd role="status"><?= $esc($payment['item_ref'] === FINIK_PILOT_SERVICE && $payment['status'] === 'paid' ? 'Доступ к радару оплачен' : finik_display_status($payment)) ?></dd>
        <dt>Номер платежа</dt><dd><?= $esc($payment['id']) ?></dd>
      </dl>
      <?php if ($checkoutUrl): ?>
        <p><?= $payment['environment'] === 'production' ? 'Оплата по ELQR через Finik. Радар на 30 дней без автоматического продления.' : 'Тестовый счёт Finik Beta. Не является боевым платежом.' ?></p>
        <a class="primary" href="<?= $esc($checkoutUrl) ?>">Открыть ELQR</a>
      <?php endif; ?>
      <?php if ($payment['status'] !== 'paid'): ?>
        <a class="action" href="?id=<?= $esc($payment['id']) ?>">Проверить статус</a>
      <?php endif; ?>
      <?php if ($isAdmin): ?>
        <a href="/root?page=finances&amp;tab=finik">К платежам</a>
      <?php else: ?>
        <a href="/account.html">Открыть кабинет</a>
      <?php endif; ?>
    <?php endif; ?>
    <nav aria-label="Документы об оплате"><a href="/offer/">Публичная оферта</a> · <a href="/refund/">Правила возврата</a> · <a href="/payment/">Способы оплаты</a> · <a href="/privacy/">Конфиденциальность</a></nav>
  </main>
</body>
</html>
