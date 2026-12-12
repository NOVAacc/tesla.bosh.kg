<?php
if (!isset($allowed,$page) || !$allowed || $page !== 'push') { http_response_code(404); exit; }
$escape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$selectedPlatforms = is_array($_POST['platforms'] ?? null) ? $_POST['platforms'] : [];
$hasNextPage = count($pushHistory) > 30;
$draftTitle = is_string($_POST['title'] ?? null) ? $_POST['title'] : '';
$draftBody = is_string($_POST['body'] ?? null) ? $_POST['body'] : '';
$newsOptions = [];
try {
  $newsOptions = ev_news_list(ev_db(), 1, 30)['items'];
} catch (Throwable $error) {
  error_log('Push campaign news options unavailable');
}
?>
<div class="shop-admin push-admin">
  <header class="shop-admin-head">
    <div>
      <h2>Уведомления<button type="button" data-help="push" aria-label="Справка. Push-рассылки" aria-haspopup="dialog"></button></h2>
      <p>Рассылки на iOS, веб и Android и история отправок.</p>
    </div>
    <?php if ($pushHistory): ?><a class="shop-secondary" href="#pushHistory">К истории</a><?php endif; ?>
  </header>

  <?php if ($pushError !== ''): ?>
    <p class="shop-notice shop-error" role="alert"><?= $escape($pushError) ?></p>
  <?php elseif (!empty($_GET['queued'])): ?>
    <p class="shop-notice" role="status">Рассылка поставлена в очередь.</p>
  <?php endif; ?>

  <section class="card push-compose" aria-labelledby="pushComposeTitle">
    <h3 id="pushComposeTitle">Новая рассылка</h3>
    <p>Сообщение получат устройства выбранных платформ, на которых разрешены уведомления.</p>
    <div class="push-compose-grid">
      <form id="pushCompose" class="shop-admin-form" method="post" action="/root?page=push">
        <input type="hidden" name="csrf" value="<?= $escape($_SESSION['csrf']) ?>">
        <input type="hidden" name="request_key" value="<?= $escape($pushRequest) ?>">
        <label>Заголовок
          <input name="title" maxlength="120" required value="<?= $escape($draftTitle) ?>">
          <small id="pushTitleCount" class="push-count" aria-hidden="true" hidden></small>
        </label>
        <label>Текст уведомления
          <textarea name="body" maxlength="255" rows="4" required><?= $escape($draftBody) ?></textarea>
          <small id="pushBodyCount" class="push-count" aria-hidden="true" hidden></small>
        </label>
        <?php if ($newsOptions): ?>
          <label>Ссылка на новость в кабинете
            <select name="news_id">
              <option value="">Без ссылки</option>
              <?php foreach ($newsOptions as $item): ?>
                <option value="<?= (int)$item['id'] ?>" <?= ($_POST['news_id'] ?? '') === (string)$item['id'] ? 'selected' : '' ?>><?= $escape($item['title']) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
        <?php endif; ?>
        <fieldset class="push-targets">
          <legend>Платформы</legend>
          <div class="push-target-grid">
            <?php foreach (EV_PUSH_PLATFORMS as $key => $label): $available = !empty($pushAvailable[$key]); ?>
              <label class="shop-choice push-target">
                <input type="checkbox" name="platforms[]" value="<?= $escape($key) ?>"
                  <?= $available ? '' : 'disabled' ?> <?= $available && in_array($key, $selectedPlatforms, true) ? 'checked' : '' ?>>
                <span><strong><?= $escape($label) ?></strong><small><?= $available ? 'Подключено' : 'Требуется настройка' ?></small></span>
              </label>
            <?php endforeach; ?>
          </div>
        </fieldset>
        <?php if (!$pushAvailable): ?>
          <p class="shop-help">Для рассылки подключите хотя бы одну платформу.</p>
        <?php endif; ?>
        <p id="pushFormError" class="shop-notice shop-error" role="alert" hidden></p>
        <div><button class="shop-primary" type="submit" <?= $pushAvailable ? '' : 'disabled' ?>>Поставить в очередь</button></div>
      </form>
      <aside class="push-preview" id="pushPreview" aria-labelledby="pushPreviewLabel" hidden>
        <h4 id="pushPreviewLabel">Предпросмотр</h4>
        <div class="push-preview-message">
          <span>Bosh Charge</span>
          <strong id="pushPreviewTitle"></strong>
          <p id="pushPreviewBody"></p>
        </div>
      </aside>
    </div>
  </section>

  <section class="push-history" id="pushHistory" aria-labelledby="pushHistoryTitle">
    <div class="shop-section-head">
      <h3 id="pushHistoryTitle">История уведомлений</h3>
      <?php if ($pushHistory): ?><a class="shop-secondary" href="/root?page=push&amp;p=<?= $pushPage ?>#pushHistory">Обновить статусы</a><?php endif; ?>
    </div>
    <?php if (!$pushHistory && $pushError === ''): ?>
      <div class="card shop-empty-state"><strong>Уведомлений пока нет</strong><p>Здесь появятся отправленные рассылки и уведомления о заказах.</p></div>
    <?php endif; ?>
    <?php foreach (array_slice($pushHistory, 0, 30) as $row): ?>
      <?php
      $order = $row['source'] === 'order';
      if (!$order) {
        $status = match (true) {
          (int)$row['total'] === 0 => ['Нет устройств', ''],
          (int)$row['queued'] > 0 => ['В очереди', 'push-status-queued'],
          (int)$row['accepted'] === 0 && (int)$row['failed'] > 0 => ['Ошибка отправки', 'push-status-failed'],
          (int)$row['failed'] > 0 => ['Завершена с ошибками', 'push-status-failed'],
          (int)$row['accepted'] === 0 => ['Пропущена', ''],
          (int)$row['skipped'] > 0 => ['Частично принята', 'is-live'],
          default => ['Принята сервисом', 'is-live'],
        };
      }
      $platforms = array_intersect_key(EV_PUSH_PLATFORMS, array_flip(explode(',', $row['platforms'])));
      ?>
      <article class="card push-entry">
        <div class="push-entry-header">
          <div>
            <p class="push-entry-meta"><?= $order ? 'Статус заказа' : 'Рассылка №'.(int)$row['id'] ?> · <?= $escape($row['created_at']) ?></p>
            <h4><?= $escape($row['title']) ?></h4>
          </div>
          <div class="push-platforms" aria-label="Статус и платформы">
            <?php if (!$order): ?><span class="shop-badge <?= $escape($status[1]) ?>"><?= $escape($status[0]) ?></span><?php endif; ?>
            <?php foreach ($platforms as $label): ?><span class="shop-badge"><?= $escape($label) ?></span><?php endforeach; ?>
          </div>
        </div>
        <p class="push-entry-body"><?= $escape($row['body']) ?></p>
        <?php if ($order): ?>
          <p class="push-entry-meta">Запись в истории Кабинета</p>
        <?php else: ?>
          <dl class="push-delivery">
            <div><dt>Устройств</dt><dd><?= (int)$row['total'] ?></dd></div>
            <div><dt>В очереди</dt><dd><?= (int)$row['queued'] ?></dd></div>
            <div class="push-delivery-accepted"><dt>Принято сервисом</dt><dd><?= (int)$row['accepted'] ?></dd></div>
            <div class="<?= (int)$row['failed'] > 0 ? 'push-delivery-failed' : '' ?>"><dt>Ошибок</dt><dd><?= (int)$row['failed'] ?></dd></div>
            <div><dt>Пропущено</dt><dd><?= (int)$row['skipped'] ?></dd></div>
          </dl>
          <?php if (!empty($row['provider_reasons'])): ?>
            <details class="push-reasons"><summary>Ответ сервиса доставки</summary><p><?= $escape($row['provider_reasons']) ?></p></details>
          <?php endif; ?>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
    <?php if ($pushPage > 1 || $hasNextPage): ?>
      <nav class="root-user-pages" aria-label="Страницы истории уведомлений">
        <?php if ($pushPage > 1): ?><a href="/root?page=push&amp;p=<?= $pushPage - 1 ?>#pushHistory">Назад</a><?php endif; ?>
        <span>Страница <?= $pushPage ?></span>
        <?php if ($hasNextPage): ?><a href="/root?page=push&amp;p=<?= $pushPage + 1 ?>#pushHistory">Далее</a><?php endif; ?>
      </nav>
    <?php endif; ?>
  </section>
</div>
<script src="/root-push.js?v=<?= hash_file('sha256', __DIR__.'/root-push.js') ?>" type="module"></script>
