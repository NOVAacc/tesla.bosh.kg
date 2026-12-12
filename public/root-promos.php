<?php
$escapePromo = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$companies = [];
try { $companies = promo_companies(); } catch (Throwable $e) { $promoError .= ' Список компаний недоступен.'; }
?>
<h2>Реклама на карте</h2>
<?php if ($promoError): ?><p role="alert"><?= $escapePromo($promoError) ?></p><?php endif ?>
<form class="donation-form" method="post">
  <input type="hidden" name="csrf" value="<?= $escapePromo($csrf) ?>">
  <strong><?= $promos['enabled'] ? 'Показ включён' : 'Вся реклама выключена' ?></strong>
  <button name="operation" value="stop">Отключить всю рекламу</button>
  <label><input type="checkbox" name="enabled" <?= $promos['enabled']?'checked':'' ?>> Показывать активные объявления</label>
  <label>Ротация <select name="seconds">
    <?php foreach ([0,10,15,30,60] as $seconds): ?>
      <option value="<?= $seconds ?>" <?= $seconds===$promos['seconds']?'selected':'' ?>><?= $seconds ? "Каждые $seconds сек." : 'Только первое активное' ?></option>
    <?php endforeach ?>
  </select></label>
  <button name="operation" value="settings">Сохранить настройки</button>
</form>
<?php foreach (array_merge(array_values($promos['items']),[[]]) as $ad): ?>
<details>
  <summary><?= $ad ? ($ad['active']?'● ':'○ ').$escapePromo($ad['title']) : '+ Новое объявление' ?></summary>
  <form class="donation-form" method="post">
    <input type="hidden" name="csrf" value="<?= $escapePromo($csrf) ?>">
    <input type="hidden" name="id" value="<?= $escapePromo($ad['id']??'') ?>">
    <label><input name="active" type="checkbox" <?= !empty($ad['active'])?'checked':'' ?>> Активно</label>
    <label>Заголовок <input required name="title" maxlength="60" value="<?= $escapePromo($ad['title']??'') ?>"></label>
    <label>При нажатии <select name="mode">
      <?php foreach (['expand'=>'Раскрыть описание','link'=>'Перейти по ссылке','company'=>'Открыть компанию на карте'] as $value=>$name): ?>
        <option value="<?= $value ?>" <?= ($ad['mode']??'')===$value?'selected':'' ?>><?= $name ?></option>
      <?php endforeach ?>
    </select></label>
    <label>Описание для раскрытия <textarea name="body" maxlength="400"><?= $escapePromo($ad['body']??'') ?></textarea></label>
    <label>Ссылка HTTPS <input name="url" maxlength="512" value="<?= $escapePromo($ad['url']??'') ?>"></label>
    <label>Компания <select name="business"><option value="">Выберите компанию</option>
      <?php foreach ($companies as $id=>$company): ?>
        <option value="<?= (int)$id ?>" <?= (string)$id===($ad['business']??'')?'selected':'' ?>><?= $escapePromo($company['name']) ?> №<?= (int)$id ?></option>
      <?php endforeach ?>
    </select></label>
    <button name="operation" value="save">Сохранить объявление</button>
    <?php if ($ad): ?><details><summary>Удалить</summary><button formnovalidate name="operation" value="delete">Подтвердить удаление</button></details><?php endif ?>
  </form>
</details>
<?php endforeach ?>
