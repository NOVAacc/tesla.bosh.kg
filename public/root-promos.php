<?php
if (empty($allowed)) { http_response_code(403); exit; }
$h = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$companies = [];
try { $companies = promo_companies(); } catch (Throwable $e) { $promoError .= ' Список компаний недоступен.'; }
$modes = ['expand'=>'Раскрыть описание','link'=>'Перейти по ссылке','company'=>'Открыть компанию на карте'];
$eligible = array_filter($promos['items'],static fn($item) => $item['active'] &&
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
    <div><h2>Реклама на карте</h2>
      <p class="pr-note"><?= $promos['enabled'] ? ($live ? 'В показе · '.count($live).' из '.count($promos['items']) : 'Показ включён, доступных объявлений нет') : 'Показ выключен для всех' ?></p>
    </div>
    <form method="post"><input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
      <button class="pr-danger" name="operation" value="stop" <?= !$promos['enabled']?'disabled':'' ?>>Отключить всю рекламу</button>
    </form>
  </div>
  <form method="post" class="pr-settings">
    <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
    <label class="pr-check"><input type="checkbox" name="enabled" <?= $promos['enabled']?'checked':'' ?>> Показывать рекламу</label>
    <label>Ротация<select name="seconds">
      <?php foreach ([0,10,15,30,60] as $seconds): ?>
        <option value="<?= $seconds ?>" <?= $seconds===$promos['seconds']?'selected':'' ?>><?= $seconds ? "Каждые $seconds сек." : 'Без ротации' ?></option>
      <?php endforeach ?>
    </select></label>
    <button name="operation" value="settings">Сохранить настройки</button>
  </form>
  <p class="pr-note">Без ротации видно первое доступное объявление. При ротации они сменяют друг друга по порядку. Карта проверяет изменения каждые 30 секунд.</p>
</section>
<section class="card">
  <div class="pr-row"><h2>Объявления · <?= count($promos['items']) ?></h2><a class="pr-add" href="?page=promos#editor">+ Новое объявление</a></div>
  <?php if (!$promos['items']): ?><p class="pr-note">Создайте первое объявление ниже. Его можно сохранить на паузе и включить позже.</p><?php endif ?>
  <?php foreach ($promos['items'] as $id=>$item):
    $state = !$item['active'] ? 'На паузе' : (!isset($eligible[$id]) ? 'Компания недоступна' :
      (isset($live[$id]) ? 'В показе' : ($promos['enabled'] ? 'В очереди' : 'Готово к показу')));
  ?>
  <article class="pr-row">
    <div><strong><?= $h($item['title']) ?></strong>
      <p class="pr-note"><span class="<?= isset($live[$id])?'pr-live':'' ?>"><?= $state ?></span> · <?= $modes[$item['mode']] ?></p>
    </div>
    <form method="post" class="pr-tools">
      <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
      <input type="hidden" name="id" value="<?= $h($id) ?>">
      <?php if ($id!==array_key_first($promos['items'])): ?><button name="operation" value="first">На первое место</button><?php endif ?>
      <button name="operation" value="<?= $item['active']?'pause':'resume' ?>"><?= $item['active']?'На паузу':'Включить' ?></button>
      <a href="?page=promos&amp;edit=<?= $h($id) ?>#editor">Изменить</a>
    </form>
  </article>
  <?php endforeach ?>
</section>
<section id="editor" class="card">
 <div class="pr-row"><h2><?= empty($ad['id'])?'Новое объявление':'Редактирование' ?></h2>
 <?php if (!empty($ad['id'])): ?><a href="?page=promos#editor">Отменить</a><?php endif ?></div>
 <div class="pr-grid">
  <form method="post" id="promoForm">
    <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
    <input type="hidden" name="id" value="<?= $h($ad['id']??'') ?>">
    <label><span data-count="title"></span>Заголовок<input name="title" required maxlength="60" placeholder="Например, скидка на адаптеры" value="<?= $h($ad['title']??'') ?>"></label>
    <label>При нажатии<select name="mode">
      <?php foreach ($modes as $value=>$name): ?>
        <option value="<?= $value ?>" <?= ($ad['mode']??'')===$value?'selected':'' ?>><?= $name ?></option>
      <?php endforeach ?>
    </select></label>
    <label data-mode="expand"><span data-count="body"></span>Описание<textarea name="body" rows="4" maxlength="400" placeholder="Расскажите об условиях предложения"><?= $h($ad['body']??'') ?></textarea></label>
    <label data-mode="link">Ссылка HTTPS<input type="url" name="url" pattern="https://.+" maxlength="512" placeholder="https://example.com" value="<?= $h($ad['url']??'') ?>"></label>
    <label data-mode="company">Компания<select name="business"><option value="">Выберите компанию</option>
      <?php foreach ($companies as $id=>$company): ?>
        <option value="<?= (int)$id ?>" <?= (string)$id===($ad['business']??'')?'selected':'' ?>><?= $h($company['name']) ?> №<?= (int)$id ?></option>
      <?php endforeach ?>
    </select></label>
    <label class="pr-check"><input name="active" type="checkbox" <?= !empty($ad['active'])?'checked':'' ?>> Включить объявление</label>
    <small class="pr-note"><?= $promos['enabled']?'Активные объявления участвуют в показе.':'Общий показ выключен. Сохранение его не включит.' ?></small>
    <button name="operation" value="save">Сохранить объявление</button>
    <?php if (!empty($ad['id'])): ?><details><summary>Удалить объявление</summary><p>Восстановить объявление после удаления нельзя.</p><button class="pr-danger" formnovalidate name="operation" value="delete">Подтвердить удаление</button></details><?php endif ?>
  </form>
  <aside id="promoPreview">
    <div class="pr-row"><strong>Превью на карте</strong><button type="button" id="prTheme" aria-pressed="false">Тёмная тема</button></div>
    <div class="pr-map">
      <div class="pr-widget">
        <button id="prTap" type="button"><small>Реклама</small><strong></strong><b aria-hidden="true"></b></button>
        <button type="button" id="prClose" aria-label="Скрыть превью">×</button>
        <p hidden></p>
      </div>
      <button type="button" id="prRestore" hidden>Вернуть превью</button>
    </div>
    <p class="pr-note" id="prHint"></p>
  </aside>
 </div>
</section>
