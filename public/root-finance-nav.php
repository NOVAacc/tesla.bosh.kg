<?php
if (!isset($allowed, $page) || !$allowed || $page !== 'finances') {
  http_response_code(404);
  exit;
}
?>
<header class="shop-admin-head">
  <div>
    <h2>Финансы<button type="button" data-help="finance" aria-label="Справка. Финансы" aria-haspopup="dialog"></button></h2>
    <p>Платежи Finik и управление доступом к платным услугам.</p>
  </div>
  <a class="shop-secondary" href="/freedompay-probe.php">Проверка Freedom Pay KG</a>
</header>
<nav class="root-menu finance-tabs" aria-label="Разделы финансов">
  <a href="/root?page=finances&amp;tab=finik"<?= !$subscriptionTab ? ' aria-current="page"' : '' ?>>Платежи Finik</a>
  <a href="/root?page=finances&amp;tab=subscriptions"<?= $subscriptionTab ? ' aria-current="page"' : '' ?>>Подписки</a>
</nav>
