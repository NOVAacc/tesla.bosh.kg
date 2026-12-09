<?php
if (!isset($allowed, $page) || !$allowed || $page !== 'finances') {
  http_response_code(404);
  exit;
}
?>
<nav class="root-menu" aria-label="Финансы">
  <a href="/root?page=finances&amp;tab=finik"<?= !$subscriptionTab ? ' aria-current="page"' : '' ?>>Finik</a>
  <a href="/root?page=finances&amp;tab=subscriptions"<?= $subscriptionTab ? ' aria-current="page"' : '' ?>>Подписки</a>
  <a href="/freedompay-probe.php">Freedom Pay KG</a>
</nav>
