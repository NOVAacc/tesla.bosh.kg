<?php
if (!isset($allowed) || !$allowed) {
  http_response_code(404);
  exit;
}
require_once __DIR__.'/api/finik-storage.php';
$finikEsc = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$finikRows = $finikEvents = [];
$finikReady = false;
$paidServicesPublic = $finikSelfAssigned = null;
$finikError = '';
try {
  $paidServicesPublic = finik_paid_services_public(ev_db());
  $finikSelfAssigned = finik_pilot_service_allowed(ev_db(), (int)$user['id']);
  $finikReady = finik_checkout_enabled(finik_config());
  $finikRows = ev_db()->query('SELECT p.*, u.email AS owner_email FROM finik_payments p LEFT JOIN users u ON u.id=p.owner_id ORDER BY p.created_at DESC, p.id DESC LIMIT 30')->fetchAll();
  $finikEvents = ev_db()->query('SELECT payment_id,event_name,http_status,created_at FROM finik_payment_events ORDER BY id DESC LIMIT 40')->fetchAll();
} catch (Throwable $error) {
  $finikError = 'Проверьте приватную конфигурацию Finik и миграцию 027.';
  $finikReady = false;
}
$finikEventLabels = [
  'created' => 'Платёж создан',
  'checkout_ready' => 'Ссылка на оплату получена',
  'checkout_uncertain' => 'Ссылка на оплату не подтверждена',
  'webhook_mismatch' => 'Данные уведомления не совпали',
  'webhook_conflict' => 'Конфликт операций Finik',
  'payment_confirmed' => 'Оплата подтверждена',
];
?>
<section class="card shop-list">
  <div class="shop-section-head">
    <div><h2>Последние платежи</h2><p>До 30 последних записей Finik.</p></div>
    <a class="shop-secondary" href="/root?page=finances&amp;tab=finik">Обновить</a>
  </div>
  <?php if ($finikError): ?><p class="shop-notice shop-error" role="alert"><?= $finikEsc($finikError) ?></p><?php endif; ?>
  <?php if ($finikRows): ?>
  <div class="root-user-table-wrap"><table class="root-user-table">
    <thead><tr><th>Назначение платежа</th><th>Пользователь</th><th>Сумма</th><th>Статус</th><th>Идентификаторы</th></tr></thead>
    <tbody>
    <?php foreach ($finikRows as $payment): ?>
      <tr>
        <td><strong><?= $finikEsc($payment['item_name']) ?></strong> · <?= $finikEsc($payment['environment']) ?></td>
        <td><?= $finikEsc($payment['owner_email'] ?? '—') ?></td>
        <td><?= number_format((int)$payment['amount_minor'] / 100, 2, ',', ' ') ?> сом</td>
        <td><span class="shop-badge<?= $payment['status'] === 'paid' ? ' is-live' : '' ?>"><?= $finikEsc(finik_display_status($payment)) ?></span></td>
        <td>
          <details class="finance-payment-ids">
            <summary>Платёж и операция</summary>
            <div><a href="/finik-payment.php?id=<?= $finikEsc($payment['id']) ?>"><?= $finikEsc($payment['id']) ?></a></div>
            <div>Операция Finik · <?= $finikEsc($payment['operation_id'] ?? '—') ?></div>
          </details>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php elseif (!$finikError): ?>
    <div class="shop-empty-state">Платежей пока нет.</div>
  <?php endif; ?>
</section>
<section class="card shop-list">
  <h2>Показ платных услуг<button type="button" data-help="paid" aria-label="Справка. Видимость платных услуг" aria-haspopup="dialog"></button></h2>
  <?php if (($_GET['visibility_saved'] ?? '') === '1'): ?><p class="shop-notice" role="status">Настройка сохранена.</p><?php endif; ?>
  <?php if ($paidServicesPublic === null): ?>
    <p class="shop-notice shop-error" role="alert">Настройка показа недоступна.</p>
  <?php else: ?>
    <form class="shop-admin-form" method="post" action="/finik-payment.php">
      <input type="hidden" name="csrf" value="<?= $finikEsc($_SESSION['csrf']) ?>">
      <input type="hidden" name="finik_action" value="paid_service_visibility">
      <label class="shop-switch">
        <span>
          <strong>Показывать платные услуги всем пользователям</strong>
          <small>В тестовом режиме подключать услуги могут назначенные аккаунты. Оплаченный доступ действует до конца срока.</small>
        </span>
        <input type="checkbox" role="switch" name="show_paid_services" value="1"<?= $paidServicesPublic ? ' checked' : '' ?>>
        <span class="shop-toggle" aria-hidden="true"></span>
      </label>
      <button class="shop-primary" type="submit">Сохранить</button>
    </form>
  <?php endif; ?>
</section>
<section class="card shop-list">
  <h2>Оплата через Finik</h2>
  <p><a class="shop-secondary" href="/finik-production-probe.php">Проверить боевой ELQR без оплаты</a></p>
  <?php if (finik_environment() === 'production'): ?>
    <p>Production · <?= $finikReady ? 'Реальные платежи включены. Радар — 100 сом за 30 дней.' : 'Новые счета отключены. Проверьте настройки Finik.' ?></p>
  <?php else: ?>
  <p><?= $finikReady ? 'Beta подключена. Тестовый платёж на 1 сом.' : 'Режим Beta выключен.' ?></p>
  <?php if ($finikReady): ?>
    <form class="shop-admin-form" method="post" action="/finik-payment.php">
      <input type="hidden" name="csrf" value="<?= $finikEsc($_SESSION['csrf']) ?>">
      <input type="hidden" name="id" value="<?= finik_uuid() ?>">
      <label>Email пользователя
        <input type="email" name="owner_email" placeholder="name@example.com">
        <small>Оставьте поле пустым, чтобы выставить платёж своему аккаунту.</small>
      </label>
      <button class="shop-primary" type="submit">Создать тестовый платёж</button>
    </form>
  <?php endif; ?>
  <?php endif; ?>
</section>
<section class="card shop-list">
  <h2>Индивидуальный доступ к «Радару зарядок»</h2>
  <p class="note">Назначенный аккаунт сможет подключить услугу при выключенном общем показе.</p>
  <?php if (($_GET['pilot_assigned'] ?? '') === '1'): ?><p class="shop-notice" role="status">Доступ к услуге открыт.</p><?php endif; ?>
  <?php if ($finikSelfAssigned): ?>
    <p>Текущему аккаунту открыт тестовый доступ.</p>
  <?php elseif ($finikSelfAssigned === false): ?>
    <form class="shop-admin-form" method="post" action="/finik-payment.php">
      <input type="hidden" name="csrf" value="<?= $finikEsc($_SESSION['csrf']) ?>">
      <input type="hidden" name="finik_action" value="assign_pilot_self">
      <button class="shop-primary" type="submit">Открыть тестовый доступ моему аккаунту</button>
    </form>
  <?php endif; ?>
  <form class="shop-admin-form" method="post" action="/finik-payment.php">
    <input type="hidden" name="csrf" value="<?= $finikEsc($_SESSION['csrf']) ?>">
    <input type="hidden" name="finik_action" value="assign_pilot_service">
    <label>Email пользователя <input type="email" name="owner_email" required></label>
    <button class="shop-primary" type="submit">Открыть доступ</button>
  </form>
</section>
<details class="card shop-list">
  <summary class="finance-disclosure">Журнал событий Finik</summary>
  <?php if ($finikEvents): ?>
  <div class="root-user-table-wrap"><table class="root-user-table">
    <thead><tr><th>Время сервера</th><th>Платёж</th><th>Событие</th><th>HTTP Finik</th></tr></thead>
    <tbody>
    <?php foreach ($finikEvents as $event): ?>
      <tr><td><?= $finikEsc($event['created_at']) ?></td>
        <td><?= $finikEsc($event['payment_id']) ?></td><td><?= $finikEsc($finikEventLabels[$event['event_name']] ?? $event['event_name']) ?></td>
        <td><?= $finikEsc((string)($event['http_status'] ?? '—')) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php elseif ($finikError): ?>
    <p class="note">Журнал недоступен.</p>
  <?php else: ?>
    <div class="shop-empty-state">Событий пока нет.</div>
  <?php endif; ?>
</details>
