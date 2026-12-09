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
  $finikReady = finik_config() !== null;
  $finikRows = ev_db()->query('SELECT p.*, u.email AS owner_email FROM finik_payments p LEFT JOIN users u ON u.id=p.owner_id ORDER BY p.created_at DESC, p.id DESC LIMIT 30')->fetchAll();
  $finikEvents = ev_db()->query('SELECT payment_id,event_name,http_status,created_at FROM finik_payment_events ORDER BY id DESC LIMIT 40')->fetchAll();
} catch (Throwable $error) {
  $finikError = 'Проверьте приватную конфигурацию Finik и миграцию 027.';
  $finikReady = false;
}
?>
<nav class="root-menu" aria-label="Финансы">
  <a href="/root?page=finances&amp;tab=finik" aria-current="page">Finik</a>
  <a href="/freedompay-probe.php">Freedom Pay KG</a>
</nav>
<section class="card">
  <h2>Показ платных услуг</h2>
  <?php if (($_GET['visibility_saved'] ?? '') === '1'): ?><p role="status">Настройка сохранена.</p><?php endif; ?>
  <?php if ($paidServicesPublic === null): ?>
    <p role="alert">Настройка показа недоступна.</p>
  <?php else: ?>
    <form method="post" action="/finik-payment.php">
      <input type="hidden" name="csrf" value="<?= $finikEsc($_SESSION['csrf']) ?>">
      <input type="hidden" name="finik_action" value="paid_service_visibility">
      <label><input type="checkbox" role="switch" name="show_paid_services" value="1"<?= $paidServicesPublic ? ' checked' : '' ?>> Показывать платные услуги всем пользователям</label>
      <p>При выключенном показе подключать услуги могут назначенные тестовые аккаунты. Уже оплаченный доступ действует до конца срока.</p>
      <button type="submit">Сохранить</button>
    </form>
  <?php endif; ?>
</section>
<section class="card">
  <h2>Тестовые платежи Finik</h2>
  <p><a href="/finik-production-probe.php">Проверка боевого ELQR без оплаты</a></p>
  <p><?= $finikReady ? 'Beta подключена. Тестовый платёж на 1 сом.' : 'Режим Beta выключен.' ?></p>
  <?php if ($finikError): ?><p role="alert"><?= $finikEsc($finikError) ?></p><?php endif; ?>
  <?php if ($finikReady): ?>
    <form method="post" action="/finik-payment.php">
      <input type="hidden" name="csrf" value="<?= $finikEsc($_SESSION['csrf']) ?>">
      <input type="hidden" name="id" value="<?= finik_uuid() ?>">
      <label>Кому выставить тестовую услугу <input type="email" name="owner_email" placeholder="Email пользователя"></label>
      <button type="submit">Создать тестовый платёж</button>
    </form>
  <?php endif; ?>
</section>
<section class="card">
  <h2>Доступ к услуге «Радар зарядок»</h2>
  <?php if (($_GET['pilot_assigned'] ?? '') === '1'): ?><p role="status">Доступ к услуге открыт.</p><?php endif; ?>
  <?php if ($finikSelfAssigned): ?>
    <p>Текущему аккаунту открыт тестовый доступ.</p>
  <?php elseif ($finikSelfAssigned === false): ?>
    <form method="post" action="/finik-payment.php">
      <input type="hidden" name="csrf" value="<?= $finikEsc($_SESSION['csrf']) ?>">
      <input type="hidden" name="finik_action" value="assign_pilot_self">
      <button type="submit">Открыть тестовый доступ моему аккаунту</button>
    </form>
  <?php endif; ?>
  <form method="post" action="/finik-payment.php">
    <input type="hidden" name="csrf" value="<?= $finikEsc($_SESSION['csrf']) ?>">
    <input type="hidden" name="finik_action" value="assign_pilot_service">
    <label>Email пользователя <input type="email" name="owner_email" required></label>
    <button type="submit">Открыть доступ</button>
  </form>
</section>
<section class="card">
  <div class="section-heading"><h2>Последние платежи</h2><a href="/root?page=finances&amp;tab=finik">Обновить</a></div>
  <?php if (!$finikRows): ?><p>Записей пока нет.</p><?php else: ?>
  <div class="root-user-table-wrap"><table class="root-user-table">
    <thead><tr><th>Платёж</th><th>Пользователь</th><th>Назначение платежа</th><th>Сумма</th><th>Статус</th><th>Операция Finik</th></tr></thead>
    <tbody>
    <?php foreach ($finikRows as $payment): ?>
      <tr>
        <td><a href="/finik-payment.php?id=<?= $finikEsc($payment['id']) ?>"><?= $finikEsc($payment['id']) ?></a></td>
        <td><?= $finikEsc($payment['owner_email'] ?? '—') ?></td>
        <td><?= $finikEsc($payment['item_name']) ?></td>
        <td><?= number_format((int)$payment['amount_minor'] / 100, 2, ',', ' ') ?> сом</td>
        <td><?= $finikEsc(finik_display_status($payment)) ?></td>
        <td><?= $finikEsc($payment['operation_id'] ?? '—') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<section class="card">
  <h2>Журнал событий</h2>
  <?php if (!$finikEvents): ?><p>Событий пока нет.</p><?php else: ?>
  <div class="root-user-table-wrap"><table class="root-user-table">
    <thead><tr><th>Время сервера</th><th>Платёж</th><th>Событие</th><th>HTTP Finik</th></tr></thead>
    <tbody>
    <?php foreach ($finikEvents as $event): ?>
      <tr><td><?= $finikEsc($event['created_at']) ?></td>
        <td><?= $finikEsc($event['payment_id']) ?></td><td><?= $finikEsc($event['event_name']) ?></td>
        <td><?= $finikEsc((string)($event['http_status'] ?? '—')) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
