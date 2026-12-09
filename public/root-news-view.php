<?php
declare(strict_types=1);
if (empty($allowed) || ($page ?? null) !== 'news') {
  http_response_code(404);
  exit;
}
$newsEsc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$newsFormAction = $newsPageUrl.($newsEditId === null ? '' : '&edit='.$newsEditId);
?>
<div class="section-heading"><h2>Новости</h2><a href="/account.html#accountNews">Открыть ленту</a></div>
<?php if ($newsError !== ''): ?>
<p role="alert"><?= $newsEsc($newsError) ?></p>
<?php elseif (isset($_GET['saved']) || isset($_GET['deleted'])): ?>
<p role="status"><?= isset($_GET['saved']) ? 'Новость сохранена.' : 'Новость удалена.' ?></p>
<?php endif; ?>
<?php if ($newsReady): ?>
<section class="faq-editor card" id="newsEditor">
  <h2><?= $newsEditId === null ? 'Новая новость' : 'Редактировать новость' ?></h2>
  <form method="post" action="<?= $newsEsc($newsFormAction) ?>">
    <input type="hidden" name="csrf" value="<?= $newsEsc($_SESSION['csrf']) ?>">
    <div class="faq-form-row">
      <label>Категория<select name="category" required>
        <?php foreach (EV_NEWS_CATEGORIES as $key=>$label): ?>
        <option value="<?= $newsEsc($key) ?>"<?= $newsForm['category'] === $key ? ' selected' : '' ?>><?= $newsEsc($label) ?></option>
        <?php endforeach; ?>
      </select></label>
      <label>Дата новости<input type="date" name="news_date" min="1000-01-01" max="9999-12-31" required value="<?= $newsEsc($newsForm['news_date']) ?>"></label>
    </div>
    <label>Заголовок<input name="title" maxlength="180" required value="<?= $newsEsc($newsForm['title']) ?>"></label>
    <label>Текст новости<textarea name="body" rows="7" maxlength="10000" required><?= "\n".$newsEsc($newsForm['body']) ?></textarea></label>
    <p>В заголовке и тексте можно использовать эмодзи с клавиатуры.</p>
    <div class="faq-buttons">
      <button type="submit" name="news_action" value="save"><?= $newsEditId === null ? 'Опубликовать новость' : 'Сохранить изменения' ?></button>
      <?php if ($newsEditId !== null): ?><a href="<?= $newsEsc($newsPageUrl) ?>">Отмена</a><?php endif; ?>
    </div>
  </form>
  <?php if ($newsEditId !== null): ?>
  <details class="news-delete">
    <summary>Удалить новость</summary>
    <form method="post" action="<?= $newsEsc($newsFormAction) ?>">
      <input type="hidden" name="csrf" value="<?= $newsEsc($_SESSION['csrf']) ?>">
      <button type="submit" name="news_action" value="delete">Подтвердить удаление</button>
    </form>
  </details>
  <?php endif; ?>
</section>
<section class="faq-admin-list">
  <div class="section-heading"><h2>Все новости</h2></div>
  <?php if (!$newsList['items']): ?><p class="note"><?= $newsPage === 1 ? 'Новостей пока нет.' : 'На этой странице нет новостей.' ?></p><?php endif; ?>
  <div class="feedback-cards">
    <?php foreach ($newsList['items'] as $item): ?>
    <article class="card feedback-card">
      <div class="section-heading">
        <div>
          <span class="muted"><?= $newsEsc(EV_NEWS_CATEGORIES[$item['category']]) ?> · <time datetime="<?= $newsEsc($item['news_date']) ?>"><?= $newsEsc(date('d.m.Y', strtotime($item['news_date']))) ?></time></span>
          <h3><?= $newsEsc($item['title']) ?></h3>
        </div>
        <a href="<?= $newsEsc($newsPageUrl.'&edit='.(int)$item['id'].'#newsEditor') ?>">Редактировать</a>
      </div>
    </article>
    <?php endforeach; ?>
  </div>
  <?php if ($newsPage > 1 || $newsList['has_more']): ?>
  <nav class="feedback-pages" aria-label="Страницы новостей">
    <?php if ($newsPage > 1): ?><a href="/root?page=news&amp;p=<?= $newsPage - 1 ?>">Назад</a><?php endif; ?>
    <span>Страница <?= $newsPage ?></span>
    <?php if ($newsList['has_more']): ?><a href="/root?page=news&amp;p=<?= $newsPage + 1 ?>">Дальше</a><?php endif; ?>
  </nav>
  <?php endif; ?>
</section>
<?php endif; ?>
