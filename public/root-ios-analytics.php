<?php
declare(strict_types=1);
if (!$allowed || $page !== 'analytics') return;
$days = filter_var($_GET['days'] ?? 30, FILTER_VALIDATE_INT);
if (!in_array($days, [1,7,30,90], true)) $days = 30;
$today = new DateTimeImmutable('today', new DateTimeZone('Asia/Bishkek'));
$from = $today->modify('-'.($days - 1).' days')->format('Y-m-d');
$escape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$activity = $downloads = $dimensions = $daily = $territories = [];
$lastStoreDay = null;
$activityError = $storeError = false;

try {
  $db = ev_db();
  $summary = $db->prepare('SELECT COUNT(DISTINCT installation_hash) installations, COUNT(DISTINCT user_id) accounts,
    COUNT(DISTINCT installation_hash,session_hash) sessions,
    COUNT(DISTINCT CASE WHEN smart_search THEN installation_hash END) smart,
    COUNT(DISTINCT CASE WHEN push_allowed THEN installation_hash END) push FROM ios_analytics_sessions WHERE day>=?');
  $summary->execute([$from]);
  $activity = $summary->fetch();
  $chart = $db->prepare('SELECT day,COUNT(DISTINCT installation_hash) AS active FROM ios_analytics_sessions WHERE day>=? GROUP BY day');
  $chart->execute([$from]);
  $daily = array_column($chart->fetchAll(), 'active', 'day');
  $families = $db->prepare("SELECT CASE WHEN model LIKE 'iPhone%' THEN 'iPhone'
    WHEN model LIKE 'iPad%' THEN 'iPad' ELSE 'Другие' END AS label,
    COUNT(DISTINCT installation_hash) AS total FROM ios_analytics_sessions WHERE day>=?
    GROUP BY label ORDER BY total DESC, label");
  $families->execute([$from]);
  $dimensions['Типы устройств'] = $families->fetchAll();
  foreach (['Модели устройств'=>'model','Версии iOS'=>'os_version','Версии Bosh Charge'=>'app_version'] as $label=>$column) {
    $query = $db->prepare("SELECT $column AS label,COUNT(DISTINCT installation_hash) AS total
      FROM ios_analytics_sessions WHERE day>=? GROUP BY $column ORDER BY total DESC, label LIMIT 20");
    $query->execute([$from]);
    $dimensions[$label] = $query->fetchAll();
  }
} catch (Throwable $e) {
  $activityError = true;
  error_log('iOS analytics dashboard: '.$e->getCode());
}
try {
  $lastStoreDay = ev_db()->query('SELECT MAX(day) FROM ios_store_downloads')->fetchColumn();
  $report = ev_db()->prepare('SELECT day, territories FROM ios_store_downloads WHERE day>=? ORDER BY day');
  $report->execute([$from]);
  foreach ($report as $row) {
    $downloads[$row['day']] = [0,0];
    foreach (json_decode($row['territories'], true, 512, JSON_THROW_ON_ERROR) as $country=>$counts) {
      $territories[$country] ??= [0,0];
      foreach ([0,1] as $i) {
        $downloads[$row['day']][$i] += $counts[$i];
        $territories[$country][$i] += $counts[$i];
      }
    }
  }
  uasort($territories, static fn($a,$b) => array_sum($b) <=> array_sum($a));
} catch (Throwable $e) {
  $storeError = true;
  error_log('iOS downloads dashboard: '.$e->getCode());
}
?>
<section aria-labelledby="iosAnalyticsTitle">
  <div class="section-heading">
    <h2 id="iosAnalyticsTitle">Аналитика iOS</h2>
    <form method="get" action="/root">
      <input type="hidden" name="page" value="analytics">
      <input type="hidden" name="tab" value="ios">
      <label for="iosAnalyticsDays">Период</label>
      <select id="iosAnalyticsDays" name="days">
        <?php foreach ([1=>'Сегодня',7=>'7 дней',30=>'30 дней',90=>'90 дней'] as $value=>$label): ?>
        <option value="<?= $value ?>"<?= $days === $value ? ' selected' : '' ?>><?= $escape($label) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit">Обновить</button>
    </form>
  </div>
  <h3>Активность в Bosh Charge</h3>
  <p class="note">Учитываются установки, где разрешена аналитика. Один аккаунт может использоваться на нескольких устройствах.</p>
  <?php if ($activityError): ?><p role="status">Данные активности пока недоступны.</p>
  <?php else: ?>
    <dl class="analytics-summary">
    <?php foreach (['installations'=>'Активные установки','accounts'=>'Активные аккаунты','sessions'=>'Сессии',
      'smart'=>'Установки с «Умным поиском»','push'=>'Установки, где пуши были разрешены'] as $key=>$label): ?>
      <div class="analytics-metric"><dt><?= $escape($label) ?></dt><dd><?= (int)$activity[$key] ?></dd></div>
    <?php endforeach; ?>
    </dl>
    <?php if (!(int)$activity['installations']): ?><p>За этот период событий нет.</p><?php endif; ?>
  <?php endif; ?>

  <h3>Загрузки из App Store</h3>
  <?php if ($storeError): ?><p role="status">Отчёты Apple пока недоступны.</p>
  <?php elseif (!$lastStoreDay): ?><p>Отчёт App Store Connect ещё не импортирован.</p>
  <?php else: ?>
    <p class="note">Последняя дата в отчёте Apple: <?= $escape($lastStoreDay) ?>. Apple публикует данные с задержкой.</p>
    <?php if (!$downloads): ?><p>За выбранный период данных Apple нет.</p>
    <?php else: ?>
    <dl>
      <dt>Первые скачивания</dt><dd><?= array_sum(array_column($downloads,0)) ?></dd>
      <dt>Повторные скачивания</dt><dd><?= array_sum(array_column($downloads,1)) ?></dd>
    </dl>
    <?php endif; ?>
  <?php endif; ?>

  <?php $dates = array_unique(array_merge(array_keys($daily),array_keys($downloads))); rsort($dates); ?>
  <?php if ($dates): ?>
  <h3>Динамика по дням</h3>
  <div class="table-wrap" tabindex="0"><table><thead><tr><th>Дата</th><th>Активные установки</th><th>Первые скачивания</th><th>Повторные</th></tr></thead><tbody>
  <?php foreach ($dates as $date): ?>
    <tr><th scope="row"><?= $escape($date) ?></th><td><?= isset($daily[$date]) ? (int)$daily[$date] : '—' ?></td>
      <td><?= $downloads[$date][0] ?? '—' ?></td><td><?= $downloads[$date][1] ?? '—' ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>

  <?php if ($territories): ?>
  <h3>Скачивания по странам и регионам App Store</h3>
  <div class="table-wrap" tabindex="0"><table><thead><tr><th>Территория</th><th>Первые</th><th>Повторные</th></tr></thead><tbody>
  <?php foreach ($territories as $country=>$counts): ?>
    <tr><th scope="row"><?= $escape($country) ?></th><td><?= (int)$counts[0] ?></td><td><?= (int)$counts[1] ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>

  <?php foreach ($dimensions as $label=>$values): if (!$values) continue; ?>
    <h3><?= $escape($label) ?></h3>
    <div class="table-wrap" tabindex="0"><table><thead><tr><th>Значение</th><th>Активные установки</th></tr></thead><tbody>
    <?php foreach ($values as $value): ?>
      <tr><th scope="row"><?= $escape($value['label']) ?></th><td><?= (int)$value['total'] ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?php endforeach; ?>
</section>
