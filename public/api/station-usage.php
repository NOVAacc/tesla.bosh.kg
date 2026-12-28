<?php
declare(strict_types=1);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__.'/account-bootstrap.php';

$id = $_GET['stationId'] ?? '';
if (!is_string($id) || strlen($id) > 512 || !preg_match('/\A(?:spark|weway|evion|tazatok|charge24|redpay):[^\x00-\x1f]+\z/', $id)) {
    http_response_code(400);
    echo json_encode(['error'=>'invalid_station']); exit;
}

function usage_summary(iterable $rows, int $now): array
{
    $counts = [];
    foreach ($rows as $row) {
        $key = $row['connector_type'];
        for ($slot = 0; $slot < 12; $slot++) {
            $bit = 1 << $slot;
            if (!($row['observed_mask'] & $bit)) continue;
            $time = (int)$row['hour_utc'] + $slot * 300;
            if ($time <= $now - 7 * 86400 || $time > $now) continue;
            $hour = (int)gmdate('G', $time + 21600);
            $counts[$key] ??= array_fill(0, 24, [0, 0]);
            $counts[$key][$hour][0]++;
            if ($row['free_mask'] & $bit) $counts[$key][$hour][1]++;
        }
    }
    $result = [];
    foreach ($counts as $key => $hours) {
        $n = array_sum(array_column($hours, 0));
        if ($n < 12) continue;
        $result[] = [
            'key'=>(string)$key, 'samples'=>$n,
            'percent'=>round(100 * array_sum(array_column($hours, 1)) / $n),
            'hours'=>array_map(static fn($h) => $h[0] ? round(100 * $h[1] / $h[0]) : null, $hours),
        ];
    }
    return $result;
}

try {
    $now = time();
    $stmt = ev_db()->prepare('SELECT hour_utc, connector_type, observed_mask, free_mask
        FROM station_availability_hourly WHERE station_id = ? AND hour_utc >= ?');
    $stmt->execute([$id, intdiv($now - 7 * 86400, 3600) * 3600]);
    $json = json_encode(usage_summary($stmt, $now), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    header('Cache-Control: public, max-age=300');
    echo $json;
} catch (Throwable $e) {
    http_response_code(503);
    echo json_encode(['error'=>'history_unavailable']);
}
