<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$api = is_file(__DIR__.'/stations.php') ? __DIR__ : __DIR__.'/../public/api';
require_once $api.'/connector-alerts.php';

function ev_availability_sample(array $snapshot, int $now, string $network = 'spark'): array
{
    if (!isset(EV_RADAR_NETWORKS[$network])) return [];
    $observed = ev_alert_observed_at($snapshot, $network);
    if ($observed <= 0 || $observed > $now || $now - $observed > 120) return [];
    $hour = intdiv($observed, 3600) * 3600;
    $bit = 1 << intdiv($observed - $hour, 300);
    $ports = $groups = $siteCoordinates = $ambiguous = [];
    $operational = ['OCCUPIED','CHARGING','BUSY','PREPARING','FINISHING','RESERVED','SUSPENDEDEV','SUSPENDEDEVSE'];
    $offline = ['UNAVAILABLE','FAULTED','OFFLINE','DISABLED','OUTOFSERVICE'];
    foreach ($snapshot['stations'] ?? [] as $station) {
        $rawId = $station['id'] ?? '';
        $lat = $station['lat'] ?? null;
        $lng = $station['lng'] ?? null;
        if (!str_starts_with($rawId, "$network:") || $rawId === "$network:"
            || !is_numeric($lat) || !is_numeric($lng) || $lat < 39 || $lat > 44 || $lng < 69 || $lng > 81
            || ($station['active'] ?? false) !== true || !empty($station['blocked']) || !empty($station['restricted'])) continue;
        $id = stationSiteId($station);
        if (strlen($id) > 512) continue;
        // A shared street address can occur in multiple cities. Don't combine their histories.
        if ($network === 'spark') {
            $siteCoordinates[$id] ??= [$lat, $lng];
            if (abs($lat - $siteCoordinates[$id][0]) > 0.015 || abs($lng - $siteCoordinates[$id][1]) > 0.015) {
                $ambiguous[$id] = true;
            }
        }
        foreach ($station['connectors'] ?? [] as $port) {
            // Keep the physical device and port identity independent of display order.
            $portId = (string) ($port['id'] ?? '');
            $key = '@'.json_encode([$rawId, $portId], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $unique = $portId !== '' && strlen($key) <= 120 && !array_key_exists($key, $ports[$id] ?? []);
            if ($portId !== '' && strlen($key) <= 120) $ports[$id][$key] = null;
            $type = ev_alert_connector_type((string) ($port['type'] ?? ''));
            if ($type === null || str_starts_with($type, '@') || strlen($type) > 120) continue;
            $status = preg_replace('/[\s_-]/', '', strtoupper((string) ($port['status'] ?? '')));
            $ocpp = strtoupper((string) ($port['ocppStatus'] ?? ''));
            if (in_array($status, $offline, true) || ($network === 'evion' && in_array($ocpp, $offline, true))) continue;
            $groups[$id][$type] ??= ['free'=>false, 'busy'=>false, 'unknown'=>false];
            $kind = ($port['available'] ?? false) === true && in_array($status, ['AVAILABLE','FREE'], true) && empty($port['pending'])
                ? 'free' : ((!empty($port['pending']) || in_array($status, $operational, true))
                    ? 'busy' : 'unknown');
            $groups[$id][$type][$kind] = true;
            if ($unique && $kind !== 'unknown') $ports[$id][$key] = $kind;
        }
    }
    $rows = [];
    foreach ($groups as $id => $types) {
        if (isset($ambiguous[$id])) continue;
        foreach ($types as $type => $s) {
            if (!$s['free'] && (!$s['busy'] || $s['unknown'])) continue;
            $rows[] = [$hour, $id, $type, $bit, $s['free'] ? $bit : 0];
        }
    }
    foreach ($ports as $id => $entries) {
        if (isset($ambiguous[$id])) continue;
        foreach ($entries as $key => $kind) {
            if ($kind !== null) $rows[] = [$hour, $id, $key, $bit, $kind === 'free' ? $bit : 0];
        }
    }
    return $rows;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;
require_once $api.'/account-bootstrap.php';
define('EV_STATIONS_LIBRARY', true);
require_once $api.'/stations.php';

$network = $argv[1] ?? 'spark';
if ($network !== '--check' && !isset(EV_RADAR_NETWORKS[$network])) exit(2);
try {
    $db = ev_db();
    if ($network === '--check') {
        $db->query('SELECT observed_mask, free_mask FROM station_availability_hourly LIMIT 0');
        echo "Availability schema OK\n";
        exit;
    }
    $now = time();
    if ($network === 'spark' && (int) gmdate('i', $now) < 5) {
        $prune = $db->prepare('DELETE FROM station_availability_hourly WHERE hour_utc < ?');
        $prune->execute([intdiv($now, 3600) * 3600 - 90 * 86400]);
    }
    $snapshot = $network === 'charge24' ? ev_charge24_snapshot() : loadStationProvider($network, 90);
    $rows = ev_availability_sample($snapshot, time(), $network);
    if (!$rows) {
        echo gmdate(DATE_ATOM)." Availability [$network]: no reliable observations\n";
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

    echo gmdate(DATE_ATOM)." Availability [$network]: recorded ".count($rows)." availability observations\n";
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR, gmdate(DATE_ATOM)." Availability [$network] collector failed (".get_class($error).")\n");
    exit(1);
}
