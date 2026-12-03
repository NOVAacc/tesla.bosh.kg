<?php if (!isset($allowed,$page) || !$allowed || $page !== 'push') { http_response_code(404); exit; }
$escape = static fn($value): string => htmlspecialchars((string)$value,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8');
?>
<section class="card">
  <h2>Отправить push-уведомление</h2>
  <p>Рассылка уйдёт на устройства, где пользователи включили уведомления.</p>
  <?php if ($pushError !== ''): ?><p role="alert"><?= $escape($pushError) ?></p><?php endif; ?>
  <?php if (!empty($_GET['queued'])): ?><p role="status">Рассылка поставлена в очередь.</p><?php endif; ?>
  <form method="post" action="/root?page=push">
    <input type="hidden" name="csrf" value="<?= $escape($_SESSION['csrf']) ?>">
    <input type="hidden" name="request_key" value="<?= $escape($pushRequest) ?>">
    <label>Заголовок <input name="title" maxlength="120" required value="<?= $escape(is_string($_POST['title'] ?? null) ? $_POST['title'] : '') ?>"></label>
    <label>Текст <textarea name="body" maxlength="255" rows="4" required><?= $escape(is_string($_POST['body'] ?? null) ? $_POST['body'] : '') ?></textarea></label>
    <fieldset>
      <legend>Платформы</legend>
      <?php foreach (EV_PUSH_PLATFORMS as $key=>$label): ?>
        <label class="check"><input type="checkbox" name="platforms[]" value="<?= $escape($key) ?>" <?= isset($pushAvailable[$key]) ? '' : 'disabled' ?>>
          <?= $escape($label) ?><?= isset($pushAvailable[$key]) ? '' : ' · требуется настройка' ?></label>
      <?php endforeach; ?>
    </fieldset>
    <button type="submit" <?= $pushAvailable ? '' : 'disabled' ?>>Поставить в очередь</button>
  </form>
</section>
<section class="card">
  <h2>История уведомлений</h2>
  <?php if (!$pushHistory && $pushError === ''): ?><p>Уведомлений пока нет.</p><?php endif; ?>
  <?php foreach (array_slice($pushHistory,0,30) as $row): ?>
    <article>
      <h3><?= $escape($row['title']) ?></h3>
      <p><?= nl2br($escape($row['body'])) ?></p>
      <p><?= $escape($row['created_at']) ?> · <?= $escape(implode(', ',array_map(static fn($key)=>EV_PUSH_PLATFORMS[$key],explode(',',$row['platforms'])))) ?></p>
      <?php if ($row['source'] === 'order'): ?>
        <p>Статус заказа · запись в истории кабинета</p>
      <?php else: ?>
        <p>Рассылка №<?= (int)$row['id'] ?> · устройств <?= (int)$row['total'] ?> · в очереди <?= (int)$row['queued'] ?> · принято сервисом <?= (int)$row['accepted'] ?> · ошибок <?= (int)$row['failed'] ?> · пропущено <?= (int)$row['skipped'] ?></p>
        <?php if (!empty($row['provider_reasons'])): ?><p><?= $escape($row['provider_reasons']) ?></p><?php endif; ?>
      <?php endif; ?>
    </article>
  <?php endforeach; ?>
  <?php if ($pushPage > 1): ?><a href="/root?page=push&amp;p=<?= $pushPage-1 ?>">Назад</a><?php endif; ?>
  <?php if (count($pushHistory) > 30): ?><a href="/root?page=push&amp;p=<?= $pushPage+1 ?>">Дальше</a><?php endif; ?>
</section>
