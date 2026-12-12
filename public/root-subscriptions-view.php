<?php
if (!isset($allowed, $subscriptionTab) || !$allowed || !$subscriptionTab) {
  http_response_code(404);
  exit;
}
require_once __DIR__.'/api/finik-storage.php';
$subscriptionEsc = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$subscriptionDate = static fn(string $text): string => (new DateTimeImmutable($text, new DateTimeZone('UTC')))
  ->setTimezone(new DateTimeZone('Asia/Bishkek'))->format('d.m.Y H:i');
$email = is_string($_GET['email'] ?? null) ? substr(trim($_GET['email']), 0, 254) : '';
$subscriptions = [];
try {
  $sql = "SELECT p.id,p.item_name,p.paid_at,p.paid_at + INTERVAL 30 DAY AS access_ends,p.access_paused,u.email
    FROM finik_payments p JOIN users u ON u.id=p.owner_id
    WHERE p.environment=? AND p.item_type='service' AND p.item_ref=? AND p.status='paid'
      AND p.paid_at > UTC_TIMESTAMP() - INTERVAL 30 DAY
      AND NOT EXISTS (
        SELECT 1 FROM finik_payments newer
        WHERE newer.owner_id=p.owner_id AND newer.environment=p.environment
          AND newer.item_type=p.item_type AND newer.item_ref=p.item_ref AND newer.status='paid'
          AND (newer.paid_at,newer.created_at,newer.id) > (p.paid_at,p.created_at,p.id)
      )";
  $args = [finik_environment(), FINIK_PILOT_SERVICE];
  if ($email !== '') {
    $sql .= ' AND u.email=?';
    $args[] = $email;
  }
  $query = ev_db()->prepare($sql.' ORDER BY p.paid_at DESC,p.created_at DESC,p.id DESC LIMIT 100');
  $query->execute($args);
  $subscriptions = $query->fetchAll();
} catch (Throwable $error) {
  $subscriptionError = $subscriptionError ?: 'Не удалось загрузить подписки.';
}
?>
<section class="card shop-list">
  <div class="shop-section-head">
    <div>
      <h2>Подписки на «Радар зарядок»<button type="button" data-help="subscriptions" aria-label="Справка. Управление подписками" aria-haspopup="dialog"></button></h2>
      <p>Включайте и приостанавливайте доступ в пределах оплаченного срока. Даты указаны по Бишкеку.</p>
    </div>
  </div>
  <form class="shop-admin-form finance-filter" method="get" action="/root">
    <input type="hidden" name="page" value="finances">
    <input type="hidden" name="tab" value="subscriptions">
    <label>Email пользователя <input type="email" name="email" placeholder="name@example.com" value="<?= $subscriptionEsc($email) ?>"></label>
    <button class="shop-primary" type="submit">Найти</button>
    <?php if ($email !== ''): ?><a class="shop-secondary" href="/root?page=finances&amp;tab=subscriptions">Сбросить</a><?php endif; ?>
  </form>
  <?php if ($subscriptionError): ?>
    <p class="shop-notice shop-error" role="alert"><?= $subscriptionEsc($subscriptionError) ?></p>
  <?php elseif (($_GET['saved'] ?? '') === '1'): ?>
    <p class="shop-notice" role="status">Доступ к подписке обновлён.</p>
  <?php endif; ?>
  <?php if ($subscriptions): ?>
    <div class="root-user-table-wrap"><table class="root-user-table">
      <thead><tr><th>Пользователь</th><th>Подписка</th><th>Начало</th><th>Окончание</th><th>Доступ<button type="button" data-help="pause" aria-label="Справка. Приостановка подписки" aria-haspopup="dialog"></button></th><th>Действие</th></tr></thead>
      <tbody>
        <?php foreach ($subscriptions as $subscription): ?>
          <?php $paused = (bool)$subscription['access_paused']; ?>
          <tr>
            <td><?= $subscriptionEsc($subscription['email']) ?></td>
            <td><?= $subscriptionEsc($subscription['item_name']) ?></td>
            <td><?= $subscriptionDate($subscription['paid_at']) ?></td>
            <td><?= $subscriptionDate($subscription['access_ends']) ?></td>
            <td><span class="shop-badge<?= $paused ? '' : ' is-live' ?>"><?= $paused ? 'Приостановлен' : 'Включён' ?></span></td>
            <td><form method="post" action="/root?page=finances&amp;tab=subscriptions">
              <input type="hidden" name="csrf" value="<?= $subscriptionEsc($_SESSION['csrf']) ?>">
              <input type="hidden" name="payment_id" value="<?= $subscriptionEsc($subscription['id']) ?>">
              <input type="hidden" name="email" value="<?= $subscriptionEsc($email) ?>">
              <button class="shop-secondary" type="submit" name="paused" value="<?= $paused ? '0' : '1' ?>"><?= $paused ? 'Включить' : 'Приостановить' ?></button>
            </form></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php elseif (!$subscriptionError): ?>
    <div class="shop-empty-state"><?= $email === '' ? 'Подписок в пределах оплаченного срока пока нет.' : 'По этому email подписок в пределах оплаченного срока не найдено.' ?></div>
  <?php endif; ?>
</section>
