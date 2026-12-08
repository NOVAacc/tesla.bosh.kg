<?php
if (!isset($allowed) || !$allowed) {
    http_response_code(404);
    return;
}
?>
<section class="card">
  <h2>Настройки умного поиска</h2>
  <?php if ($smartError): ?><p role="alert"><?= $smartEscape($smartError) ?></p><?php endif; ?>
  <?php if (isset($_GET['saved'])): ?><p role="status">Изменения сохранены.</p><?php endif; ?>
  <?php if ($smartSettings): ?>
  <form method="post" class="faq-editor">
    <input type="hidden" name="csrf" value="<?= $smartEscape($_SESSION['csrf']) ?>">
    <label class="check"><input type="checkbox" name="enabled" value="1" <?= $smartSettings['enabled'] ? 'checked' : '' ?>> Умный поиск включён</label>
    <label>Продолжительность фонового поиска, мин
      <input type="number" name="duration" min="1" max="180" required value="<?= (int) $smartSettings['duration_minutes'] ?>">
    </label>
    <label>Радиус по умолчанию
      <select name="radius">
        <?php foreach (SMART_RADII as $km): ?>
        <option value="<?= $km ?>" <?= $km === (int) $smartSettings['radius_km'] ? 'selected' : '' ?>><?= $km ?> км</option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Интервал проверки, мин
      <input type="number" name="interval" min="1" max="5" required value="<?= (int) $smartSettings['interval_minutes'] ?>">
    </label>
    <button type="submit">Сохранить</button>
  </form>
  <?php endif; ?>
</section>
<?php if ($smartMetrics): ?>
<section class="card">
  <h2>Статистика умного поиска</h2>
  <div class="table-wrap"><table>
    <thead><tr><th>Показатель</th><th>Значение</th></tr></thead>
    <tbody>
      <?php foreach ($smartMetrics as $name=>$value): ?>
      <tr><td><?= $smartEscape($name) ?></td><td><?= $smartEscape((string) $value) ?></td></tr>
      <?php endforeach; ?>
    </tbody>
  </table></div>
  <h3>Популярные настройки</h3>
  <div class="table-wrap"><table>
    <thead><tr><th>Настройка</th><th>Выбрано в поисках</th></tr></thead>
    <tbody>
    <?php foreach (['types'=>'Разъёмы','operators'=>'Компании','radius'=>'Радиусы'] as $key=>$name): ?>
      <tr><th scope="row"><?= $smartEscape($name) ?></th><td>
      <?php
      $entries = [];
      foreach ($smartPopular[$key] as $value=>$count) {
          $label = $key === 'radius' ? "$value км" : ($key === 'operators' ? ($smartCatalog['operators'][$value] ?? $value) : $value);
          $entries[] = $label.' — '.$count;
      }
      echo $smartEscape(implode(' · ',$entries) ?: '—');
      ?>
      </td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</section>
<section class="card">
  <h2>Активные поиски</h2>
  <?php if (!$smartActive): ?><p>Активных поисков нет.</p><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Пользователь</th><th>Разъёмы</th><th>Компании</th><th>Радиус</th><th>Осталось</th><th>Действие</th></tr></thead>
    <tbody>
      <?php foreach ($smartActive as $search): $criteria = json_decode($search['criteria'],true); ?>
      <tr>
        <td><?= $smartEscape($search['email']) ?></td>
        <td><?= $smartEscape(implode(', ',$criteria['types'])) ?></td>
        <td><?= $smartEscape(implode(', ',array_map(fn ($key) => $smartCatalog['operators'][$key] ?? $key,$criteria['operators']))) ?></td>
        <td><?= (int) $criteria['radius'] ?> км</td><td><?= (int) ceil(max(0,$search['expires_at']-time())/60) ?> мин</td>
        <td><form method="post"><input type="hidden" name="csrf" value="<?= $smartEscape($_SESSION['csrf']) ?>"><button name="cancel" value="<?= (int) $search['id'] ?>">Завершить</button></form></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table></div>
  <p>
    <?php if ($smartPage > 1): ?><a href="/root?page=smart&amp;p=<?= $smartPage-1 ?>">Назад</a><?php endif; ?>
    <?php if ($smartMore): ?><a href="/root?page=smart&amp;p=<?= $smartPage+1 ?>">Далее</a><?php endif; ?>
  </p>
  <?php endif; ?>
</section>
<?php endif; ?>
