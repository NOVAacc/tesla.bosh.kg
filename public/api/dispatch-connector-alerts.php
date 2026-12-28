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
            $title = 'Разъём освободился';
            $body = $alert['connector_type'].' · '.$stationName;
            if (preg_match('/\A.{1,252}/us', $body, $prefix) && $body !== $prefix[0]) $body = $prefix[0].'…';
            $db->prepare('INSERT INTO user_notifications (user_id,event_key,title,body,station_id) VALUES (?,?,?,?,?)')
                ->execute([$alert['user_id'], 'connector:'.$alert['id'], $title, $body, $alert['station_id']]);

            $devices = ev_alert_devices($db, (int) $alert['user_id'], $platforms);
            if ($devices) {
                $db->prepare('INSERT INTO push_campaigns (request_key,title,body,platforms,expires_at) VALUES (?,?,?,?,?)')
                    ->execute([bin2hex(random_bytes(16)), $title, $body, implode(',', array_unique(array_column($devices, 0))), time() + 300]);
                $campaign = (int) $db->lastInsertId();
                $delivery = $db->prepare('INSERT INTO push_campaign_deliveries (campaign_id,platform,token,user_id) VALUES (?,?,?,?)');
                foreach ($devices as [$platform, $token]) {
                    $delivery->execute([$campaign, $platform, $token, $alert['user_id']]);
                }
            }
            ev_finish_connector_activity($db, (string) $alert['id'], 'free');
            $db->prepare('DELETE FROM connector_alerts WHERE id=?')->execute([$alert['id']]);
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function ev_dispatch_connector_activities(PDO $db, string $network): void
{
    $now = time();
    $db->prepare('DELETE FROM connector_live_activities WHERE network=? AND end_at<=?')
        ->execute([$network, $now - 300]);
    $config = ev_push_config();
    if (!$config || empty($config['APNS_PRIVATE_KEY'])) return;
    $query = $db->prepare('SELECT * FROM connector_live_activities WHERE network=? AND end_at<=? ORDER BY end_at LIMIT 8');
    $query->execute([$network, $now]);
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $activity) {
        $outcome = $activity['outcome'];
        $payload = json_encode(['aps'=>[
            'timestamp'=>$now, 'event'=>'end',
            'dismissal-date'=>$outcome === 'free' ? $now + 120 : $now,
            'content-state'=>['startedAt'=>(int) $activity['started_at'], 'expiresAt'=>(int) $activity['expires_at'],
                'outcome'=>$outcome],
        ]], JSON_THROW_ON_ERROR);
        $remaining = [];
        if (!empty($activity['group_ids'])) {
            $pending = $db->prepare('SELECT id, expires_at FROM connector_alerts
                WHERE user_id=? AND expires_at>? AND FIND_IN_SET(id, ?) ORDER BY expires_at, id');
            $pending->execute([$activity['user_id'], $now, $activity['group_ids']]);
            $remaining = $pending->fetchAll(PDO::FETCH_ASSOC);
            $ids = array_map('strval', array_column($remaining, 'id'));
            $deadline = (int) ($remaining[0]['expires_at'] ?? $now);
            $aps = ['timestamp'=>$now, 'event'=>$remaining ? 'update' : 'end',
                'content-state'=>['startedAt'=>(int) $activity['started_at'], 'expiresAt'=>$deadline,
                    'outcome'=>$remaining ? 'waiting' : $outcome, 'activeIDs'=>$ids]];
            if ($remaining) $aps['stale-date'] = (int) end($remaining)['expires_at'];
            else $aps['dismissal-date'] = $now;
            $payload = json_encode(['aps'=>$aps], JSON_THROW_ON_ERROR);
        }
        $failure = null;
        $sent = ev_send_apns_payload($config, $activity['token'], $payload, [
            'content-type: application/json', 'apns-topic: kg.bosh.tesla.push-type.liveactivity',
            'apns-push-type: liveactivity', 'apns-priority: 10', 'apns-expiration: '.($now + 120),
        ], $failure);
        if ($sent && $remaining) {
            $db->prepare("UPDATE connector_live_activities SET group_ids=?, alert_id=?, expires_at=?, end_at=?,
                outcome='expired', revision=revision+1 WHERE token=? AND revision=?")
                ->execute([implode(',', $ids), $ids[0], $deadline, $deadline, $activity['token'], $activity['revision']]);
        } elseif ($sent || preg_match('/ (Unregistered|BadDeviceToken)$/', $failure ?? '')) {
            $db->prepare('DELETE FROM connector_live_activities WHERE token=? AND end_at=? AND revision=?')
                ->execute([$activity['token'], $activity['end_at'], $activity['revision']]);
        }
    }
}

$db = ev_db();
if (in_array('--check', $argv, true)) {
    $db->query('SELECT 1 FROM connector_alerts LIMIT 0');
    $db->query('SELECT 1 FROM connector_live_activities LIMIT 0');
    $db->query('SELECT station_id FROM user_notifications LIMIT 0');
    $db->query('SELECT expires_at FROM push_campaigns LIMIT 0');
    exit;
}

$network = $argv[1] ?? '';
if (!isset(EV_RADAR_NETWORKS[$network])) exit(1);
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

    $snapshot = $network === 'charge24' ? ev_charge24_snapshot() : loadStationProvider($network, 55);
    $observed = ev_alert_observed_at($snapshot, $network);
    if ($observed > time()) return;
    if ($observed < time() - ($network === 'redpay' ? REDPAY_MAX_AGE : 60)) return;
    $stationGroups = [];
    $names = [];
    foreach ($snapshot['stations'] as $station) {
        $id = $station['id'];
        $stationGroups[$id][] = $station;
        $names[$id] = implode(' · ', array_filter([$station['name'] ?? '', $station['address'] ?? '']));
        if (($site = stationSiteId($station)) !== $id) {
            $stationGroups[$site][] = $station;
            $names[$site] = $station['siteName'] ?? $station['address'];
        }
    }
    $availability = [];
    foreach ($alerts as $alert) {
        if ($observed < (int) $alert['created_at']) continue;
        $id = $alert['station_id'];
        $availability[$id] ??= ev_alert_ports($stationGroups[$id] ?? [], $id);
        if (empty($availability[$id][$alert['connector_type']]['free'])) continue;
        if ($network === 'redpay' && !redpay_release_observed(
            $stationGroups[$id], $alert['connector_type'], (int) $alert['created_at'], $observed
        )) continue;
        try {
            ev_queue_connector_alert($db, $alert, $names[$id], $platforms);
        } catch (Throwable $error) {
            error_log('Connector alert queue failed for subscription '.$alert['id']);
        }
    }
} finally {
    try {
        ev_dispatch_connector_activities($db, $network);
    } finally {
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$key]);
    }
}
