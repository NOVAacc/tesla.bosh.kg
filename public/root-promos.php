<?php
if (empty($allowed)) { http_response_code(403); exit; }
$h = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$companies = [];
try { $companies = promo_companies(); } catch (Throwable $e) { $promoError .= ' Список компаний недоступен.'; }
$modes = ['expand'=>'Раскрыть описание','link'=>'Перейти по ссылке','company'=>'Открыть компанию на карте'];
$now = time();
$deadline = static fn($ts) => (new DateTimeImmutable('@'.$ts))->setTimezone(new DateTimeZone('Asia/Bishkek'))->format('d.m.Y H:i');
$eligible = array_filter($promos['items'],static fn($item) => $item['active'] && !promo_expired($item, $now) &&
    ($item['mode'] !== 'company' || isset($companies[$item['business']])));
$live = $promos['enabled'] ? ($promos['seconds'] ? $eligible : array_slice($eligible,0,1,true)) : [];
$editId = (string)($_GET['edit'] ?? '');
$ad = $promos['items'][$editId] ?? [];
if ($promoError && ($_POST['operation'] ?? '') === 'save') {
    $ad = array_map(static fn($v)=>is_string($v)?$v:'',$_POST);
}
$notice = ['save'=>'Объявление сохранено','stop'=>'Вся реклама выключена','settings'=>'Настройки сохранены',
    'pause'=>'Показ приостановлен','resume'=>'Объявление включено','first'=>'Порядок обновлён','delete'=>'Объявление удалено'];
?>
<?php if ($promoError): ?><p role="alert"><?= $h($promoError) ?></p><?php endif ?>
<?php if (isset($notice[$promoDone])): ?><p role="status"><?= $notice[$promoDone] ?></p><?php endif ?>
<section class="card">
  <div class="pr-row">
    <div><h2>Реклама на карте<button type="button" data-help="ads" aria-label="Справка. Показ рекламы" aria-haspopup="dialog"></button></h2>
      <p class="pr-note"><?= $promos['enabled'] ? ($live ? 'В показе · '.count($live).' из '.count($promos['items']) : 'Показ включён, доступных объявлений нет') : 'Показ выключен для всех' ?><button type="button" data-help="stats" aria-label="Справка. Аналитика рекламы" aria-haspopup="dialog"></button></p>
    </div>
    <form method="post"><input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
      <button class="pr-danger" name="operation" value="stop" <?= !$promos['enabled']?'disabled':'' ?>>Отключить всю рекламу</button>
    </form>
  </div>
  <form method="post" class="pr-settings">
    <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
    <label class="pr-check"><input type="checkbox" name="enabled" <?= $promos['enabled']?'checked':'' ?>> Показывать рекламу</label>
    <label for="prSeconds"><span>Ротация<button type="button" data-help="interval" aria-label="Справка. Интервал ротации" aria-haspopup="dialog"></button></span><select id="prSeconds" name="seconds">
      <?php foreach ([0,10,15,30,60] as $seconds): ?>
        <option value="<?= $seconds ?>" <?= $seconds===$promos['seconds']?'selected':'' ?>><?= $seconds ? "Каждые $seconds сек." : 'Без ротации' ?></option>
      <?php endforeach ?>
    </select></label>
    <button name="operation" value="settings">Сохранить настройки</button>
  </form>
  <p class="pr-note">Без ротации видно первое доступное объявление.<button type="button" data-help="rotation" aria-label="Справка. Ротация" aria-haspopup="dialog"></button> При ротации они сменяют друг друга по порядку. Карта проверяет изменения каждые 30 секунд.</p>
</section>
<section class="card">
  <div class="pr-row"><h2>Объявления · <?= count($promos['items']) ?></h2><button type="button" data-help="priority" aria-label="Справка. Приоритет объявлений" aria-haspopup="dialog"></button><a class="pr-add" href="?page=promos#editor">+ Новое объявление</a></div>
  <?php if (!$promos['items']): ?><p class="pr-note">Создайте первое объявление ниже. Его можно сохранить на паузе и включить позже.</p><?php endif ?>
  <?php foreach ($promos['items'] as $id=>$item):
    $expired = promo_expired($item, $now);
    $state = !$item['active'] ? 'На паузе' : (!isset($eligible[$id]) ? 'Компания недоступна' :
      (isset($live[$id]) ? 'В показе' : ($promos['enabled'] ? 'В очереди' : 'Готово к показу')));
  ?>
  <article class="pr-row">
    <div><strong><?= $h($item['title']) ?></strong>
      <p class="pr-note"><span class="<?= isset($live[$id])?'pr-live':'' ?>"><?= $expired ? 'Срок истёк' : $state ?></span> · <?= isset($item['image'])?'Картинка':'Текст' ?> · <?= $modes[$item['mode']] ?></p>
      <p class="pr-note"><?= empty($item['days']) ? 'Без ограничения срока' : $item['days'].' дн. · '.(empty($item['expiresAt']) ? 'Ожидает запуска' : 'до '.$deadline($item['expiresAt']).' (Бишкек)') ?></p>
    </div>
    <form method="post" class="pr-tools">
      <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
      <input type="hidden" name="id" value="<?= $h($id) ?>">
      <?php if ($id!==array_key_first($promos['items'])): ?><button name="operation" value="first">На первое место</button><?php endif ?>
      <?php if (!$expired): ?><button name="operation" value="<?= $item['active']?'pause':'resume' ?>"><?= $item['active']?'На паузу':'Включить' ?></button><?php endif ?>
      <a href="?page=promos&amp;edit=<?= $h($id) ?>#editor"><?= $expired ? 'Продлить' : 'Изменить' ?></a>
    </form>
  </article>
  <?php endforeach ?>
</section>
<section id="editor" class="card">
 <div class="pr-row"><h2><?= empty($ad['id'])?'Новое объявление':'Редактирование' ?></h2>
 <?php if (!empty($ad['id'])): ?><a href="?page=promos#editor">Отменить</a><?php endif ?></div>
 <div class="pr-grid">
  <form method="post" id="promoForm" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
    <input type="hidden" name="id" value="<?= $h($ad['id']??'') ?>">
    <label>Формат баннера<select name="format">
      <option value="text">Текст</option>
      <option value="image" <?= ($ad['format']??'')==='image'?'selected':'' ?>>Картинка</option>
    </select></label>
    <div id="prUpload" hidden>
      <label>Картинка баннера<input type="file" name="banner" accept="image/jpeg,image/png,image/webp"></label>
      <p class="pr-note">JPG, PNG или WebP до 2 МБ. Рекомендуем 1400 × 200 пикселей. На узких экранах края обрезаются, важное разместите по центру.</p>
      <?php if (!empty($promos['items'][$editId]['image'])): ?><p class="pr-note">Чтобы оставить текущую картинку, не выбирайте новый файл.</p><?php endif ?>
    </div>
    <label><span data-count="title"></span><span id="prTitleLabel">Заголовок</span><input name="title" required maxlength="60" placeholder="Например, скидка на адаптеры" value="<?= $h($ad['title']??'') ?>"></label>
    <label>При нажатии<select name="mode">
      <?php foreach ($modes as $value=>$name): ?>
        <option value="<?= $value ?>" <?= ($ad['mode']??'')===$value?'selected':'' ?>><?= $name ?></option>
      <?php endforeach ?>
    </select></label>
    <label data-mode="expand"><span data-count="body"></span>Описание<textarea name="body" rows="4" maxlength="400" placeholder="Расскажите об условиях предложения"><?= $h($ad['body']??'') ?></textarea></label>
    <label data-mode="link">Ссылка HTTPS или WhatsApp<input type="text" name="url" autocapitalize="none" spellcheck="false" maxlength="8192" placeholder="wa.me/996… или +996…" value="<?= $h($ad['url']??'') ?>"><small class="pr-note">Для WhatsApp можно ввести номер с кодом страны или вставить ссылку с готовым сообщением.</small></label>
    <label data-mode="company">Компания<select name="business"><option value="">Выберите компанию</option>
      <?php foreach ($companies as $id=>$company): ?>
        <option value="<?= (int)$id ?>" <?= (string)$id===($ad['business']??'')?'selected':'' ?>><?= $h($company['name']) ?> №<?= (int)$id ?></option>
      <?php endforeach ?>
    </select></label>
    <label for="prDays"><span>Срок показа в днях<button type="button" data-help="days" aria-label="Справка. Срок показа" aria-haspopup="dialog"></button></span><input type="number" id="prDays" name="days" min="1" max="9999" step="1" inputmode="numeric" placeholder="Без ограничения" value="<?= $h($ad['days']??'') ?>"></label>
    <small class="pr-note">Отсчёт начинается, когда включены объявление и общий показ. Один день равен 24 часам. Пауза и ожидание в очереди входят в срок. Пустое поле снимает ограничение.</small>
    <?php $previous = $promos['items'][$editId] ?? []; if (!empty($previous['expiresAt'])): ?>
      <small class="pr-note">Текущий срок до <?= $deadline($previous['expiresAt']) ?> (Бишкек). Изменение числа дней сохраняет дату старта.</small>
      <label class="pr-check"><input type="checkbox" name="restart" <?= (isset($_POST['restart']) || promo_expired($previous,$now))?'checked':'' ?>> Начать новый срок при включении</label>
    <?php endif ?>
    <label class="pr-check"><input name="active" type="checkbox" <?= !empty($ad['active']) && !promo_expired($previous,$now)?'checked':'' ?>> Включить объявление</label>
    <small class="pr-note"><?= $promos['enabled']?'Активные объявления участвуют в показе.':'Общий показ выключен. Сохранение его не включит.' ?></small>
    <button name="operation" value="save">Сохранить объявление</button>
    <?php if (!empty($ad['id'])): ?><details><summary>Удалить объявление</summary><p>Восстановить объявление после удаления нельзя.</p><button class="pr-danger" formnovalidate name="operation" value="delete">Подтвердить удаление</button></details><?php endif ?>
  </form>
  <aside id="promoPreview">
    <div class="pr-row"><strong>Превью на карте</strong><button type="button" id="prTheme" aria-pressed="false">Тёмная тема</button></div>
    <div class="pr-map">
      <div class="pr-widget">
        <button id="prTap" type="button"><small>Реклама</small><img hidden alt="" data-saved="<?= empty($promos['items'][$editId]['image']) ? '' : '/root?page=promos&amp;previewImage='.$h($editId).'&amp;v='.$h($promos['items'][$editId]['image']) ?>"><strong></strong><b aria-hidden="true"></b></button>
        <button type="button" id="prClose" aria-label="Скрыть превью">×</button>
        <p hidden></p>
      </div>
      <button type="button" id="prRestore" hidden>Вернуть превью</button>
    </div>
    <p class="pr-note" id="prHint"></p>
  </aside>
 </div>
</section>

<?php
$reportPath = promo_path().'.reports';
$reports = is_file($reportPath) ? json_decode(file_get_contents($reportPath),true) : [];
?>
<details style="margin:20px 0;overflow-wrap:anywhere">
  <summary style="cursor:pointer">Жалобы на рекламу (<?= count($reports ?? []) ?>)</summary>
  <p>Последние 500 жалоб. Чтобы остановить показ, поставьте объявление на паузу в списке рекламы.</p>
  <?php foreach ($reports ?? [] as $report): $ad = $report['item']; ?>
    <p><strong><?= $h(PROMO_REASONS[$report['reason']]) ?></strong> · <?= $h($deadline($report['time'])) ?><br>
    <?= $h($ad['title']) ?> · ID <?= $h($ad['id']) ?><br>
    <?= $h($ad['body'] ?? '') ?> <?= $h($ad['url'] ?? '') ?></p>
  <?php endforeach; ?>
</details>
