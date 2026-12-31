<?php
declare(strict_types=1);
if (empty($allowed) || ($page ?? '') !== 'security') { http_response_code(404); exit; }
require_once __DIR__.'/api/traffic-monitor.php';
$now=time();
$policy=bc_policy(BC_TRAFFIC_DIR);
$reads=bc_read_summary(BC_TRAFFIC_DIR,$now);
$report=bc_report(BC_TRAFFIC_DIR,$now);
$today=gmdate('Y-m-d',$now+21600);
$fmt=static fn($n)=>number_format((int)$n,0,',',' ');
$esc=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
?>
<section aria-labelledby="securityTitle">
  <div class="section-heading"><h2 id="securityTitle">Безопасность API</h2><a href="/root?page=security">Обновить</a></div>
  <p class="note"><?= $policy['active']?'Ограничение включено':'Наблюдение без блокировок' ?> · Бишкек · <?= gmdate('d.m.Y H:i',$now+21600) ?></p>
  <?php if (isset($_GET['saved'])): ?><p role="status"><?= $_GET['saved']==='1'?'Настройки сохранены.':'Не удалось сохранить. Проверьте порог и права записи.' ?></p><?php endif; ?>
  <h3>Карта и история · текущая минута</h3>
  <p class="note">Порог применяется отдельно к каждому разделу для GET с одного IP. У клиентов мобильного оператора может быть общий IP. Превышение в режиме защиты даёт HTTP 429 до конца минуты. При обновлении страницы показатели пересчитываются.</p>
  <?php foreach ($reads as $route=>$stats): ?>
    <p><strong><?= BC_ROUTES[$route] ?></strong> · максимум с одного адреса <?= $fmt($stats['peak']) ?> · отклонено <?= $fmt($stats['blocked']) ?></p>
    <?php if ($stats['alerts']): ?><p role="alert"><strong>Порог превышен. Источников — <?= $fmt($stats['alerts']) ?></strong></p><?php endif; ?>
  <?php endforeach; ?>
  <form method="post" action="/root?page=security">
    <input type="hidden" name="csrf" value="<?= $esc($csrf??'') ?>">
    <label>Запросов в минуту <input type="number" min="60" max="6000" required name="limit" value="<?= $policy['limit'] ?>"></label>
    <label>Режим <select name="mode">
      <option value="observe">Только наблюдение</option>
      <option value="active" <?= $policy['active']?'selected':'' ?>>Ограничивать</option>
    </select></label>
    <button type="submit">Сохранить</button>
  </form>
  <?php if (!$report['days']): ?>
    <p role="status">Записей пока нет. Если после открытия карты счётчики остаются пустыми, проверьте права записи в закрытую папку статистики.</p>
  <?php endif; ?>
  <div class="analytics-summary">
  <?php foreach (['За текущую минуту'=>$report['minute'],'С начала часа'=>$report['hour'],'Сегодня'=>$report['days'][$today]??0,'Пик за минуту сегодня'=>$report['peak']] as $label=>$n): ?>
    <div class="analytics-metric"><span><?= $label ?></span><strong><?= $fmt($n) ?></strong></div>
  <?php endforeach; ?>
  </div>
  <h3>События за сегодня</h3>
  <div class="analytics-summary">
  <?php foreach (['auth'=>'Нет доступа · 401 и 403','limited'=>'Превышен лимит · 429','client'=>'Прочие ошибки 4xx','server'=>'Ошибки сервера · 5xx'] as $key=>$label): ?>
    <div class="analytics-metric"><span><?= $label ?></span><strong><?= $fmt($report['results'][$key]??0) ?></strong></div>
  <?php endforeach; ?>
  </div>
  <p class="note">Ответ 401 возможен у гостя. Повторяющиеся ошибки и пики запросов требуют проверки.</p>
  <?php foreach (['routes'=>['Раздел за сегодня',BC_ROUTES],'platforms'=>['Платформа за сегодня',['Web'=>'Web','iOS'=>'iOS','Android'=>'Android','unknown'=>'Не определена']]] as $group=>[$title,$labels]): ?>
    <div class="analytics-table-wrap"><table class="analytics-table">
    <thead><tr><th><?= $title ?></th><th>Запросы</th></tr></thead><tbody>
    <?php foreach ($labels as $key=>$label): ?><tr><td><?= $label ?></td><td><?= $fmt($report[$group][$key]??0) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
  <?php endforeach; ?>
  <h3>Самые активные источники сегодня</h3>
  <div class="analytics-table-wrap"><table class="analytics-table"><thead><tr><th>Код источника</th><th>Запросы</th><th>Пик за минуту</th></tr></thead><tbody>
  <?php foreach (array_slice($report['sources'],0,10,true) as $code=>[$total,$peak]): ?>
    <tr><td><?= $esc(substr((string)$code,0,10)) ?></td><td><?= $fmt($total) ?></td><td><?= $fmt($peak) ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$report['sources']): ?><tr><td colspan="3">Пока нет данных</td></tr><?php endif; ?>
  </tbody></table></div>
  <p class="note">Код меняется в полночь. У пользователей одной сети может быть общий код. В рейтинг попадают первые 512 источников каждого часа. Платформа определяется приблизительно.</p>
  <h3>Запросы по дням за последние 168 часов</h3>
  <div class="analytics-table-wrap"><table class="analytics-table"><thead><tr><th>Дата</th><th>Запросы</th></tr></thead><tbody>
  <?php foreach ($report['days'] as $date=>$total): ?><tr><td><?= $esc($date) ?></td><td><?= $fmt($total) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <p class="note">Учитываются пять разделов API. При одновременной записи часть запросов может пропускаться, чтобы не задерживать ответы.</p>
</section>
