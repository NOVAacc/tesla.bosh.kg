<?php
if (empty($allowed) || ($page ?? '') !== 'share') { http_response_code(404); exit; }
$escapeShare = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<section class="card faq-editor">
  <h2>Рассказать другу</h2>
  <?php if ($shareError): ?><p role="alert"><?= $escapeShare($shareError) ?></p>
  <?php elseif (isset($_GET['saved'])): ?><p role="status">Настройки сохранены.</p><?php endif; ?>
  <?php if ($shareData): ?>
  <form id="shareEditor" method="post" action="/root?page=share">
    <input type="hidden" name="csrf" value="<?= $escapeShare($csrf) ?>">
    <label>Надпись на кнопке<input name="label" required maxlength="20" value="<?= $escapeShare($shareData['label']) ?>"></label>
    <?php foreach ([
      'style'=>['Цвет кнопки',['auto'=>'Как «Умный поиск»','gold'=>'Жёлтый','graphite'=>'Графитовый']],
      'icon'=>['Значок',['share'=>'Поделиться','send'=>'Бумажный самолёт','none'=>'Без значка']],
      'spacing'=>['Перед ссылками',['normal'=>'Пустая строка','compact'=>'Перенос строки']]
    ] as $key=>[$caption,$choices]): ?>
      <label><?= $caption ?><select name="<?= $key ?>">
        <?php foreach ($choices as $value=>$text): ?>
          <option value="<?= $value ?>"<?= $shareData[$key] === $value ? ' selected' : '' ?>><?= $text ?></option>
        <?php endforeach ?>
      </select></label>
    <?php endforeach ?>
    <label>Заголовок для системного меню<input name="title" maxlength="80" required value="<?= $escapeShare($shareData['title']) ?>"></label>
    <label>Текст сообщения<textarea name="message" rows="6" maxlength="1500" required><?= $escapeShare($shareData['message']) ?></textarea></label>
    <?php foreach (['url'=>'Основная ссылка','ios'=>'App Store (необязательно)','android'=>'Android (необязательно)'] as $key=>$caption): ?>
      <label><?= $caption ?><input type="url" name="<?= $key ?>" maxlength="512" placeholder="https://" <?= $key==='url'?'required':'' ?> value="<?= $escapeShare($shareData[$key]) ?>"></label>
    <?php endforeach ?>
    <p>Все заполненные ссылки получит любой адресат. Мессенджер может скрыть системный заголовок или добавить свою карточку ссылки.</p>
    <aside id="sharePreview">
      <h3>Предпросмотр</h3>
      <button type="button" class="app-share" disabled></button>
      <h4></h4><pre></pre>
    </aside>
    <div class="faq-buttons"><button type="submit">Сохранить</button><button class="secondary" type="reset">Отменить правки</button></div>
  </form>
  <script defer src="/share-format.js?v=1"></script>
  <?php endif ?>
</section>
