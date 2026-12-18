<?php
declare(strict_types=1);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=300');
require_once __DIR__.'/account-bootstrap.php';

$id = $_GET['stationId'] ?? '';
if (!is_string($id) || strlen($id) > 512 || !preg_match('/\\A(?:spark|weway|evion|tazatok|redpay):[^\\x00-\\x1f]+\\z/i', $id)) {
    http_response_code(400);
    echo json_encode(['error'=>'invalid_station']); exit;
}
$days = (int) ($_GET['days'] ?? 7);
if (!in_array($days, [1, 7, 30], true)) $days = 7;
try {
    $db = ev_db();
    $since = intdiv(time() - $days * 86400, 3600) * 3600;
    $stmt = $db->prepare('SELECT hour_utc, connector_type, observed_mask, free_mask
        FROM station_availability_hourly WHERE station_id = ? AND hour_utc >= ? ORDER BY hour_utc');
    $stmt->execute([$id, $since]);
    $types = []; $hours = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $type = (string) $row['connector_type'];
        $observed = (int) $row['observed_mask'];
        $free = (int) $row['free_mask'];
        $types[$type] ??= ['observations'=>0,'free'=>0];
        for ($slot = 0; $slot < 12; $slot++) {
            $bit = 1 << $slot;
            if (!($observed & $bit)) continue;
            $types[$type]['observations']++;
            $hour = (int) gmdate('G', (int) $row['hour_utc'] + $slot * 300 + 21600);
            $hours[$hour] ??= ['observations'=>0,'free'=>0];
            $hours[$hour]['observations']++;
            if ($free & $bit) { $types[$type]['free']++; $hours[$hour]['free']++; }
        }
    }
    $result = [];
    foreach ($types as $type => $counts) {
        $n = $counts['observations'];
        if ($n < 12) continue;
        $result[] = ['type'=>$type, 'observations'=>$n,
            'availabilityPercent'=>round($counts['free'] * 100 / $n)];
    }
    $best = null; $bestRate = -1;
    foreach ($hours as $hour => $counts) {
        if ($counts['observations'] < 12) continue;
        $rate = $counts['free'] / $counts['observations'];
        if ($rate > $bestRate) { $bestRate = $rate; $best = (int) $hour; }
    }
    echo json_encode(['days'=>$days,'types'=>$result,'bestHour'=>$best,
        'note'=>'Доля наблюдений с хотя бы одним свободным разъёмом данного типа. Время Бишкек (UTC+6). Это не прогноз и не история отдельных рукавов.'],
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(503);
    echo json_encode(['error'=>'history_unavailable']);
}
