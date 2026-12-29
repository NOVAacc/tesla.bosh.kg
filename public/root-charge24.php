<?php
if (empty($allowed) || ($page ?? '') !== 'dashboard') return;
$health24 = json_decode((string) @file_get_contents('/home/g143326/charge24/collector-status.json'), true);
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
  <?php if (($health24['until'] ?? 0) > time()): ?>
    <p>Пауза до <?= $fmt24($health24['until']) ?> по Бишкеку. Затем сбор возобновится по расписанию.</p>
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
