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
</section>
