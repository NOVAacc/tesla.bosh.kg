<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/push-campaigns.php';
require_once __DIR__.'/connector-alerts.php';
require_once __DIR__.'/stations.php';

function ev_queue_connector_alert(PDO $db, array $alert, string $stationName, array $platforms): void
{
    $db->beginTransaction();
    try {
        $user = $db->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');
        $user->execute([$alert['user_id']]);
        $pending = $db->prepare('SELECT 1 FROM connector_alerts WHERE id=? AND expires_at>? FOR UPDATE');
        $pending->execute([$alert['id'], time()]);
        if ($user->fetchColumn() && $pending->fetchColumn()) {
            $devices = ev_alert_devices($db, (int) $alert['user_id'], $platforms);
            if ($devices) {
                $title = 'Разъём освободился';
                $body = $alert['connector_type'].' · '.$stationName;
                if (preg_match('/\A.{1,252}/us', $body, $prefix) && $body !== $prefix[0]) $body = $prefix[0].'…';
                $db->prepare('INSERT INTO push_campaigns (request_key,title,body,platforms,expires_at) VALUES (?,?,?,?,?)')
                    ->execute([bin2hex(random_bytes(16)), $title, $body, implode(',', array_unique(array_column($devices, 0))), time() + 300]);
                $campaign = (int) $db->lastInsertId();
                $delivery = $db->prepare('INSERT INTO push_campaign_deliveries (campaign_id,platform,token,user_id) VALUES (?,?,?,?)');
                foreach ($devices as [$platform, $token]) {
                    $delivery->execute([$campaign, $platform, $token, $alert['user_id']]);
                }
                $db->prepare('INSERT INTO user_notifications (user_id,event_key,title,body,station_id) VALUES (?,?,?,?,?)')
                    ->execute([$alert['user_id'], 'connector:'.$alert['id'], $title, $body, $alert['station_id']]);
                $db->prepare('DELETE FROM connector_alerts WHERE id=?')->execute([$alert['id']]);
            }
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

$db = ev_db();
if (in_array('--check', $argv, true)) {
    $db->query('SELECT 1 FROM connector_alerts LIMIT 0');
    $db->query('SELECT station_id FROM user_notifications LIMIT 0');
    $db->query('SELECT expires_at FROM push_campaigns LIMIT 0');
    exit;
}

$network = $argv[1] ?? '';
if (!isset(EV_ALERT_CACHE_KEYS[$network])) exit(1);
$lock = $db->prepare('SELECT GET_LOCK(?,0)');
$key = 'tesla_bosh_connector_alerts_'.$network;
$lock->execute([$key]);
if ((int) $lock->fetchColumn() !== 1) exit;
try {
    $db->prepare('DELETE FROM connector_alerts WHERE network=? AND expires_at<=?')->execute([$network, time()]);
    $query = $db->prepare('SELECT * FROM connector_alerts WHERE network=? AND expires_at>?');
    $query->execute([$network, time()]);
    $alerts = $query->fetchAll();
    if (!$alerts) return;
    $platforms = array_keys(ev_push_platforms_available());
    if (!$platforms) return;

    $snapshot = loadStationProvider($network, 55);
    $observed = ev_alert_observed_at($snapshot);
    if ($observed < time() - 60) return;
    $stationGroups = [];
    $names = [];
    foreach ($snapshot['stations'] as $station) {
        $id = $station['id'];
        $stationGroups[$id][] = $station;
        $names[$id] = implode(' · ', array_filter([$station['name'] ?? '', $station['address'] ?? '']));
        if ($network === 'spark' && ($site = sparkSiteId($station)) !== $id) {
            $stationGroups[$site][] = $station;
            $names[$site] = $station['address'];
        }
    }
    $availability = [];
    foreach ($alerts as $alert) {
        if ($observed < (int) $alert['created_at']) continue;
        $id = $alert['station_id'];
        $availability[$id] ??= ev_alert_ports($stationGroups[$id] ?? [], $id);
        if (empty($availability[$id][$alert['connector_type']]['free'])) continue;
        try {
            ev_queue_connector_alert($db, $alert, $names[$id], $platforms);
        } catch (Throwable $error) {
            error_log('Connector alert queue failed for subscription '.$alert['id']);
        }
    }
} finally {
    $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$key]);
}
