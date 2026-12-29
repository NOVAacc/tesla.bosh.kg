<?php
if (empty($allowed) || ($page ?? '') !== 'dashboard') return;
$health24 = json_decode((string) @file_get_contents('/home/g143326/charge24/collector-status.json'), true);
$interval24 = (int) @file_get_contents($charge24File);
if (!in_array($interval24, $charge24Intervals, true)) $interval24 = 5;
$run24 = $health24['last_run'] ?? null;
$now24 = time();
$next24 = max($health24['until'] ?? 0, ($health24['started_at'] ?? 0) + 60 * $interval24);
$counts24 = [];
if (is_array($run24)) {
    $counts24['Последний сбор'] = [$run24['requests'], $run24['successful'], $run24['limited']];
    foreach (['За час' => 3600, 'За 24 часа' => 86400] as $name24 => $span24) {
        $total24 = $ok24 = $errors24 = 0;
        foreach ($health24['events'] ?? [] as [$when24, $result24]) {
            if ($when24 <= $now24 - $span24) continue;
            ++$total24;
            if ($result24 === 1) ++$ok24;
            if ($result24 === 429) ++$errors24;
        }
        $counts24[$name24] = [$total24, $ok24, $errors24];
    }
}
$fmt24 = static function ($value): string {
    if (!is_int($value) || $value <= 0) return '—';
    return (new DateTimeImmutable('@' . $value))->setTimezone(new DateTimeZone('Asia/Bishkek'))->format('d.m.Y H:i:s');
};
$msg24 = match ($health24['error'] ?? null) {
    '429' => '429 · Сервис ограничил частоту запросов',
    'timeout' => 'Истекло время ожидания',
    'snapshot' => 'Снимок не обновлён',
    'failed' => 'Ошибка запуска или сбора',
    default => !empty($health24['success']) ? 'Последний сбор успешен' : 'Нет отчёта о запуске',
};
?>
<section class="bc-overview" aria-labelledby="collector24">
  <h2 id="collector24">Сбор данных Charge24</h2>
  <p><?= $msg24 ?></p>
  <p>Последняя попытка <?= $fmt24($health24['attempt'] ?? null) ?> · Успешный сбор <?= $fmt24($health24['success'] ?? null) ?> (Бишкек)</p>
  <form method="post" action="/root#collector24">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
    <label for="interval24">Интервал сбора</label>
    <select id="interval24" name="charge24_interval">
      <?php foreach ($charge24Intervals as $min24): ?>
        <option value="<?= $min24 ?>"<?= $interval24 === $min24 ? ' selected' : '' ?>><?= $min24 ?> мин</option>
      <?php endforeach; ?>
    </select>
    <button type="submit">Сохранить</button>
  </form>
  <?php if ($charge24Error): ?>
    <p role="alert">Не удалось сохранить интервал. Проверьте доступ к каталогу коллектора.</p>
  <?php elseif (isset($_GET['interval_saved'])): ?>
    <p role="status">Интервал сохранён.</p>
  <?php endif; ?>
  <?php if (($health24['until'] ?? 0) > $now24): ?>
    <p>Пауза после 429 до <?= $fmt24($health24['until']) ?>. Смена интервала её не отменяет.</p>
  <?php endif; ?>
  <p>Следующий сбор при запуске cron<?= $next24 > $now24 ? ' не раньше ' . $fmt24($next24) . ' (Бишкек)' : '' ?>.</p>
  <?php if ($counts24): ?>
    <table>
      <caption>Запросы GraphQL</caption>
      <thead><tr><th scope="col">Период</th><th scope="col">Всего</th><th scope="col">Успешно</th><th scope="col">429</th></tr></thead>
      <tbody>
        <?php foreach ($counts24 as $period24 => $values24): ?>
          <tr><th scope="row"><?= $period24 ?></th>
          <?php foreach ($values24 as $value24): ?><td><?= (int)$value24 ?></td><?php endforeach; ?></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <p>Последний сбор · <?= (float)$run24['seconds'] ?> с · Станций получено <?= isset($run24['stations']) ? (int)$run24['stations'] : '—' ?></p>
    <p>Статистика с <?= $fmt24($health24['tracking_since'] ?? null) ?> по Бишкеку. Учитываются завершённые запуски коллектора.</p>
  <?php else: ?>
    <p>Статистика GraphQL появится после первого сбора с новой версией.</p>
  <?php endif; ?>
  <?php
    $limit24 = $health24['last_limit'] ?? null;
    if (is_array($limit24) && $limit24):
      $esc24 = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
      $retry24 = match (true) {
          !array_key_exists('retry_after', $limit24) => 'нет данных о заголовке',
          $limit24['retry_after'] === null => 'заголовок отсутствует',
          $limit24['retry_after'] === '[invalid]' => 'нестандартное значение скрыто',
          default => $limit24['retry_after'] . (is_numeric($limit24['retry_after']) ? ' с' : ''),
      };
      $graph24 = $limit24['graphql'] ?? [];
  ?>
    <details>
      <summary>Последняя ошибка 429 · <?= $fmt24($limit24['response_at'] ?? $limit24['at'] ?? null) ?> (Бишкек)</summary>
      <p>Запрос № <?= $esc24($limit24['request_number'] ?? '—') ?> · HTTP <?= $esc24($limit24['http_status'] ?? '—') ?> · <?= $esc24($limit24['source'] ?? '—') ?></p>
      <?php if (!empty($limit24['server_date'])): ?>
        <p>Время сервера (Date) · <?= $esc24($limit24['server_date']) ?></p>
      <?php endif; ?>
      <p><strong>Retry-After</strong> · <?= $esc24($retry24) ?></p>
      <p>Пауза коллектора · <?= (int)($limit24['pause_seconds'] ?? 0) ?> с
        <?php if (isset($limit24['backoff_seconds'])): ?>
          · По правилу повторных ошибок <?= (int)$limit24['backoff_seconds'] ?> с
        <?php endif; ?>
      </p>
      <?php if (!empty($graph24['message'])): ?>
        <p>Сообщение GraphQL · <?= $esc24($graph24['message']) ?></p>
      <?php endif; ?>
      <?php foreach (['GraphQL' => $graph24['extensions'] ?? [], 'Лимиты' => $limit24['rate_limits'] ?? []] as $label24 => $fields24): ?>
        <?php if (is_array($fields24) && $fields24): ?>
          <p><?= $label24 ?> · <?php foreach ($fields24 as $key24 => $val24): ?>
            <code><?= $esc24($key24) ?> = <?= $esc24($val24) ?></code>
          <?php endforeach; ?></p>
        <?php endif; ?>
      <?php endforeach; ?>
    </details>
  <?php endif; ?>
</section>
