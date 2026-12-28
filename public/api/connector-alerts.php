<?php
declare(strict_types=1);
require_once __DIR__.'/station-cache.php';

const EV_CONNECTOR_ALERT_FREE_PLAN = ['maxActive' => 3, 'durationMinutes' => 30];
const EV_CONNECTOR_ALERT_RADAR_PLAN = ['maxActive' => 10, 'durationMinutes' => 120];

function ev_alert_limit_reached(array $plan, int $activeCount): bool
{
    return $plan['maxActive'] !== null && $activeCount >= $plan['maxActive'];
}

function ev_connector_alert_plan(PDO $db, int $userId): array
{
    require_once __DIR__.'/finik-storage.php';
    $payment = finik_pilot_service_payment($db, $userId);
    return ($payment['status'] ?? null) === 'paid' && empty($payment['access_paused'])
        ? EV_CONNECTOR_ALERT_RADAR_PLAN : EV_CONNECTOR_ALERT_FREE_PLAN;
}

const EV_ALERT_CACHE_KEYS = [
    'spark' => 'spark-v4', 'weway' => 'weway',
    'evion' => 'evion', 'tazatok' => 'tazatok', 'redpay' => 'redpay',
];

const EV_RADAR_NETWORKS = EV_ALERT_CACHE_KEYS + ['charge24'=>'snapshot'];

function ev_charge24_snapshot(): array
{
    if (!defined('EV_STATIONS_LIBRARY')) define('EV_STATIONS_LIBRARY', true);
    require_once __DIR__.'/stations.php';
    return charge24MapSnapshot((string)@file_get_contents('/home/g143326/charge24/soc.json'), time());
}

function ev_alert_connector_type(string $raw): ?string
{
    $key = preg_replace('/[\s_\-\/]/', '', strtoupper(trim($raw)));
    return match (true) {
        in_array($key, ['', 'UNKNOWN', 'UNDETERMINED'], true) => null,
        in_array($key, ['CCCS1', 'CCS1'], true) => 'CCS1',
        $key === 'CG105', str_contains($key, 'CHADEMO') => 'CHAdeMO',
        $key === 'CTESLA' => 'Tesla',
        str_contains($key, 'CCS2'), in_array($key, ['CCS', 'COMBO2'], true) => 'CCS2',
        preg_match('/GBT\(?DC\)?/', $key) === 1 => 'GB/T (DC)',
        preg_match('/GBT\(?AC\)?/', $key) === 1 => 'GB/T (AC)',
        str_contains($key, 'GBT'), $key === 'GB' => 'GB/T',
        str_contains($key, 'TYPE2'), $key === 'MENNEKES' => 'Type 2',
        str_contains($key, 'TYPE1'), $key === 'J1772' => 'Type 1',
        str_contains($key, 'NACS'), str_contains($key, 'TESLA') => 'NACS',
        default => trim($raw),
    };
}

function ev_alert_ports(array $stations, string $id): array
{
    $ports = [];
    foreach ($stations as $station) {
        if ($station['id'] !== $id && stationSiteId($station) !== $id) continue;
        foreach ($station['connectors'] as $port) {
            $type = ev_alert_connector_type((string) ($port['type'] ?? ''));
            if ($type === null || !preg_match('/\A[^\p{Cc}]{1,120}\z/u', $type)) continue;
            $ports[$type] ??= ['free' => false, 'busy' => false];
            if (($station['active'] ?? true) === false || !empty($station['blocked'])) continue;
            $ports[$type]['free'] = $ports[$type]['free'] || ($port['available'] ?? false) === true;
            $status = preg_replace('/[\s_\-]/', '', strtoupper((string) ($port['status'] ?? '')));
            $ports[$type]['busy'] = $ports[$type]['busy'] || !empty($port['pending']) ||
                in_array($status, ['OCCUPIED','CHARGING','BUSY','SUSPENDEDEV','SUSPENDEDEVSE','PREPARING','FINISHING','RESERVED'], true);
        }
    }
    return $ports;
}

function redpay_release_observed(array $stations, string $type, int $since, int $observed): bool
{
    foreach ($stations as $station) {
        foreach ($station['connectors'] as $port) {
            if (($port['available'] ?? false) !== true || ev_alert_connector_type($port['type'] ?? '') !== $type) continue;
            $changed = strtotime($port['lastStatusUpdate'] ?? '') ?: 0;
            if ($changed >= $since && $changed <= $observed + 5) return true;
        }
    }
    return false;
}

function ev_alert_observed_at(?array $snapshot, string $network = ''): int
{
    if (($snapshot['source'] ?? null) !== ($network === 'charge24' ? 'snapshot' : 'live') || !empty($snapshot['error'])) return 0;
    return strtotime($snapshot['updatedAt'] ?? '') ?: 0;
}

function ev_alert_devices(PDO $db, int $userId, array $platforms): array
{
    $devices = [];
    foreach ($platforms as $platform) {
        $query = $platform === 'ios'
            ? $db->prepare('SELECT token FROM ios_push_devices WHERE user_id=? AND expires_at>?')
            : $db->prepare('SELECT token FROM fcm_push_devices WHERE user_id=? AND expires_at>? AND platform=?');
        $args = [$userId, time()];
        if ($platform !== 'ios') $args[] = $platform;
        $query->execute($args);
        foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $token) $devices[] = [$platform, $token];
    }
    return $devices;
}

function ev_register_connector_activity(PDO $db, int $userId, array $input): never
{
    ev_csrf($input);
    $token = $input['activityToken'];
    $id = $input['alertId'] ?? null;
    if (!is_string($token) || !preg_match('/\A(?:[a-f0-9]{2}){16,128}\z/', $token) ||
        !is_string($id) || !preg_match('/\A[0-9]{1,20}\z/', $id)) {
        ev_response(400, ['error'=>'Некорректные данные таймера.']);
    }
    $ids = $input['alertIds'] ?? [$id];
    if (!is_array($ids) || count($ids) > 10 || ($ids[0] ?? null) !== $id ||
        array_filter($ids, static fn($v) => !is_string($v) || !preg_match('/^[0-9]{1,20}$/D', $v)) ||
        count(array_unique($ids)) !== count($ids)) {
        ev_response(400, ['error'=>'Некорректный список ожиданий.']);
    }
    $db->beginTransaction();
    try {
        $db->prepare('SELECT id FROM users WHERE id=? FOR UPDATE')->execute([$userId]);
        $query = $db->prepare('SELECT network, created_at, expires_at FROM connector_alerts
            WHERE id=? AND user_id=? AND expires_at>? FOR UPDATE');
        $query->execute([$id, $userId, time()]);
        $alert = $query->fetch(PDO::FETCH_ASSOC);
        if ($alert && count($ids) > 1) {
            $check = $db->prepare('SELECT id FROM connector_alerts WHERE user_id=? AND expires_at>? AND FIND_IN_SET(id, ?) FOR UPDATE');
            $check->execute([$userId, time(), implode(',', $ids)]);
            if (count($check->fetchAll(PDO::FETCH_COLUMN)) !== count($ids)) $alert = false;
        }
        if ($alert) {
            $db->prepare('INSERT INTO connector_live_activities
                (token,alert_id,user_id,network,started_at,expires_at,end_at,group_ids) VALUES (?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE token=token')
                ->execute([$token, $id, $userId, $alert['network'], $alert['created_at'], $alert['expires_at'], $alert['expires_at'], count($ids) > 1 ? implode(',', $ids) : null]);
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
    ev_response($alert ? 200 : 409, ['ok'=>(bool) $alert]);
}

function ev_finish_connector_activity(PDO $db, string $id, string $outcome): void
{
    $db->prepare('UPDATE connector_live_activities SET outcome=?, end_at=?, revision=revision+1 WHERE (alert_id=? OR FIND_IN_SET(?,group_ids)) AND (group_ids IS NOT NULL OR outcome=\'expired\')')
        ->execute([$outcome, time(), $id, $id]);
}

function ev_connector_alert_account(string $method, array $input): never
{
    require_once __DIR__.'/push-campaigns.php';
    $user = ev_require_user();
    $db = ev_db();
    if ($method === 'POST' && array_key_exists('activityToken', $input)) {
        ev_register_connector_activity($db, (int) $user['id'], $input);
    }
    $id = $input['stationId'] ?? null;
    $summary = $method === 'GET' && $id === null;
    if (!$summary && (!is_string($id) || strlen($id) > 1024 ||
        !preg_match('/\A(spark|weway|evion|tazatok|charge24|redpay):[^\p{Cc}]+\z/u', $id, $parts))) {
        ev_response(400, ['error'=>'Некорректная станция.']);
    }
    $snapshot = $summary ? null : ($parts[1] === 'charge24'
        ? ev_charge24_snapshot() : readCache(cachePath(EV_ALERT_CACHE_KEYS[$parts[1]])));
    if (!$summary && $parts[1] === 'redpay') {
        require_once __DIR__.'/redpay.php';
        if (!redpay_enabled() || redpay_token() === ''
            || ev_alert_observed_at($snapshot) < time() - REDPAY_MAX_AGE) $snapshot = null;
    }
    $ports = !$summary && ev_alert_observed_at($snapshot, $parts[1]) >= time() - 300 ? ev_alert_ports($snapshot['stations'], $id) : [];
    if ($method === 'GET') {
        $query = $db->prepare('SELECT id, station_id, connector_type, expires_at FROM connector_alerts
            WHERE user_id=? AND expires_at>? ORDER BY created_at DESC, id DESC');
        $now = time();
        $query->execute([$user['id'], $now]);
        $active = array_map(static fn(array $alert): array => [
            'id'=>(string) $alert['id'], 'stationId'=>$alert['station_id'],
            'type'=>$alert['connector_type'], 'expiresAt'=>(int) $alert['expires_at'],
        ], $query->fetchAll(PDO::FETCH_ASSOC));
        if ($summary) ev_response(200, ['active'=>$active, 'serverTime'=>$now, 'csrf'=>$_SESSION['csrf']]);
        $devices = ev_alert_devices($db, (int) $user['id'], array_keys(ev_push_platforms_available()));
        $watching = array_column(array_filter($active, static fn(array $alert): bool => $alert['stationId'] === $id), 'type');
        $types = [];
        foreach ($ports as $type => $port) {
            $types[] = ['type'=>(string) $type, 'free'=>$port['free'], 'canWatch'=>$port['busy'] && !$port['free']];
        }
        $plan = ev_connector_alert_plan($db, (int) $user['id']);
        // Older app builds interpret null as one station.
        $plan['unlimited'] = $plan['maxActive'] === null;
        $plan['maxActive'] ??= 2147483647;
        ev_response(200, $plan + ['types'=>$types, 'watching'=>$watching, 'active'=>$active, 'serverTime'=>$now, 'pushReady'=>(bool) $devices,
            'csrf'=>$_SESSION['csrf']]);
    }

    ev_csrf($input);
    $type = $input['type'] ?? null;
    $watch = $input['watch'] ?? null;
    if (!is_string($type) || !preg_match('/\A[^\p{Cc}]{1,120}\z/u', $type) || !is_bool($watch)) {
        ev_response(400, ['error'=>'Выберите тип разъёма.']);
    }
    $replaceId = $input['replaceId'] ?? null;
    if ($replaceId !== null && (!is_string($replaceId) || !ctype_digit($replaceId))) {
        ev_response(400, ['error'=>'Некорректная подписка.']);
    }
    $key = hash('sha256', $id."\0".$type, true);
    if ($watch && !empty($ports[$type]['free'])) ev_response(409, ['error'=>'Разъём уже свободен.']);
    if ($watch && empty($ports[$type]['busy'])) ev_response(409, ['error'=>'Сейчас нет подтверждённых данных о занятости разъёма. Обновите карту.']);

    $db->beginTransaction();
    try {
        $db->prepare('SELECT id FROM users WHERE id=? FOR UPDATE')->execute([$user['id']]);
        $now = time();
        $db->prepare('DELETE FROM connector_alerts WHERE user_id=? AND expires_at<=?')->execute([$user['id'], $now]);
        $query = $db->prepare('SELECT id, target_key, station_id, expires_at FROM connector_alerts WHERE user_id=? FOR UPDATE');
        $query->execute([$user['id']]);
        $active = $query->fetchAll(PDO::FETCH_ASSOC);
        $existing = null;
        foreach ($active as $alert) {
            if ($alert['target_key'] === $key) $existing = $alert;
        }
        if (!$watch) {
            if ($existing) {
                ev_finish_connector_activity($db, (string) $existing['id'], 'cancelled');
                $db->prepare('DELETE FROM connector_alerts WHERE user_id=? AND id=?')->execute([$user['id'], $existing['id']]);
            }
            $db->commit();
            ev_response(200, ['ok'=>true]);
        }
        if ($existing) {
            $expires = (int) $existing['expires_at'];
        } else {
            $plan = ev_connector_alert_plan($db, (int) $user['id']);
            $replacement = null;
            $sameStation = false;
            foreach ($active as $alert) {
                if ((string) $alert['id'] === $replaceId
                    && ($plan === EV_CONNECTOR_ALERT_FREE_PLAN || $alert['station_id'] === $id)) {
                    $replacement = $alert;
                } elseif ($alert['station_id'] === $id) {
                    $sameStation = true;
                }
            }
            if ($sameStation || ev_alert_limit_reached($plan, count($active) - (int) ($replacement !== null))) {
                $db->rollBack();
                $error = $sameStation ? 'На этой станции уже включено ожидание. Обновите карточку, чтобы сменить разъём.'
                    : 'Достигнут лимит станций (' . $plan['maxActive'] . '). Отмените одно ожидание, чтобы добавить новую станцию.';
                ev_response(409, ['error'=>$error]);
            }
            if ($replacement !== null) {
                ev_finish_connector_activity($db, (string) $replacement['id'], 'cancelled');
                $db->prepare('DELETE FROM connector_alerts WHERE user_id=? AND id=?')->execute([$user['id'], $replacement['id']]);
            }
            $expires = $now + 60 * $plan['durationMinutes'];
            $db->prepare('INSERT INTO connector_alerts (user_id,target_key,network,station_id,connector_type,created_at,expires_at)
                VALUES (?,?,?,?,?,?,?)')->execute([$user['id'], $key, $parts[1], $id, $type, $now, $expires]);
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
    ev_response(200, ['ok'=>true, 'expiresAt'=>$expires]);
}
