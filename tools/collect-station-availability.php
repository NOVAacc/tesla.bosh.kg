<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$api = is_file(__DIR__.'/stations.php') ? __DIR__ : __DIR__.'/../public/api';
require_once $api.'/connector-alerts.php';

function ev_availability_sample(array $snapshot, int $now): array
{
    $observed = ev_alert_observed_at($snapshot);
    if ($observed <= 0 || $observed > $now || $now - $observed > 120) return [];
    $hour = intdiv($observed, 3600) * 3600;
    $bit = 1 << intdiv($observed - $hour, 300);
    $groups = [];
    foreach ($snapshot['stations'] ?? [] as $station) {
        // Bishkek metro pilot, including stations just outside the city boundary.
        if (!str_starts_with($station['id'] ?? '', 'spark:')
            || ($station['lat'] ?? 0) < 42.78 || ($station['lat'] ?? 0) > 42.98
            || ($station['lng'] ?? 0) < 74.43 || ($station['lng'] ?? 0) > 74.78
            || ($station['active'] ?? false) !== true || !empty($station['blocked'])) continue;
        $id = sparkSiteId($station);
        if (strlen($id) > 512) continue;
        foreach ($station['connectors'] ?? [] as $port) {
            $type = ev_alert_connector_type((string) ($port['type'] ?? ''));
            if ($type === null || strlen($type) > 120) continue;
            $status = preg_replace('/[\s_-]/', '', strtoupper((string) ($port['status'] ?? '')));
            if (in_array($status, ['UNAVAILABLE','FAULTED','OFFLINE','DISABLED','OUTOFSERVICE'], true)) continue;
            $groups[$id][$type] ??= ['free'=>false, 'busy'=>false, 'unknown'=>false];
            $kind = ($port['available'] ?? false) === true && $status === 'AVAILABLE' && empty($port['pending'])
                ? 'free' : ((!empty($port['pending']) || in_array($status,
                    ['OCCUPIED','CHARGING','BUSY','PREPARING','FINISHING','RESERVED','SUSPENDEDEV','SUSPENDEDEVSE'], true))
                    ? 'busy' : 'unknown');
            $groups[$id][$type][$kind] = true;
        }
    }
    $rows = [];
    foreach ($groups as $id => $types) {
        foreach ($types as $type => $s) {
            if (!$s['free'] && (!$s['busy'] || $s['unknown'])) continue;
            $rows[] = [$hour, $id, $type, $bit, $s['free'] ? $bit : 0];
        }
    }
    return $rows;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;
require_once $api.'/account-bootstrap.php';
define('EV_STATIONS_LIBRARY', true);
require_once $api.'/stations.php';

try {
    $db = ev_db();
    if (in_array('--check', $argv, true)) {
        $db->query('SELECT observed_mask, free_mask FROM station_availability_hourly LIMIT 0');
        echo "Availability schema OK\n";
        exit;
    }
    $now = time();
    $snapshot = loadStationProvider('spark', 60);
    $rows = ev_availability_sample($snapshot, time());
    if (!$rows) {
        echo gmdate(DATE_ATOM)." Availability: no reliable observations\n";
        exit;
    }

    $db->beginTransaction();
    // The first reliable observation for a 5-minute slot wins, even on retries.
    $write = $db->prepare('INSERT INTO station_availability_hourly
        (hour_utc, station_id, connector_type, observed_mask, free_mask) VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
        free_mask = free_mask | (VALUES(free_mask) & ~observed_mask),
        observed_mask = observed_mask | VALUES(observed_mask)');
    foreach ($rows as $row) $write->execute($row);
    $db->commit();

    if ((int) gmdate('i', $now) < 5) {
        $prune = $db->prepare('DELETE FROM station_availability_hourly WHERE hour_utc < ?');
        $prune->execute([intdiv($now, 3600) * 3600 - 90 * 86400]);
    }
    echo gmdate(DATE_ATOM)." Availability: recorded ".count($rows)." station/type observations\n";
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR, gmdate(DATE_ATOM)." Availability collector failed (".get_class($error).")\n");
    exit(1);
}
