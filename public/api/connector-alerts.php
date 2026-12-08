<?php
declare(strict_types=1);
require_once __DIR__.'/station-cache.php';

const EV_CONNECTOR_ALERT_DURATION_MINUTES = 15;

const EV_ALERT_CACHE_KEYS = [
    'spark' => 'spark-v4', 'charge24' => 'charge24', 'weway' => 'weway',
    'evion' => 'evion', 'tazatok' => 'tazatok',
];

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
        if ($station['id'] !== $id && (!str_starts_with($id, 'spark:site:') || sparkSiteId($station) !== $id)) continue;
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

function ev_alert_observed_at(?array $snapshot): int
{
    if (($snapshot['source'] ?? null) !== 'live' || !empty($snapshot['error'])) return 0;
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

function ev_connector_alert_account(string $method, array $input): never
{
    require_once __DIR__.'/push-campaigns.php';
    $user = ev_require_user();
    $id = $input['stationId'] ?? null;
    if (!is_string($id) || strlen($id) > 1024 ||
        !preg_match('/\A(spark|charge24|weway|evion|tazatok):[^\p{Cc}]+\z/u', $id, $parts)) {
        ev_response(400, ['error'=>'Некорректная станция.']);
    }
    $db = ev_db();
    $snapshot = readCache(cachePath(EV_ALERT_CACHE_KEYS[$parts[1]]));
    $ports = ev_alert_observed_at($snapshot) >= time() - 300 ? ev_alert_ports($snapshot['stations'], $id) : [];
    if ($method === 'GET') {
        $devices = ev_alert_devices($db, (int) $user['id'], array_keys(ev_push_platforms_available()));
        $query = $db->prepare('SELECT connector_type FROM connector_alerts WHERE user_id=? AND station_id=? AND expires_at>?');
        $query->execute([$user['id'], $id, time()]);
        $types = [];
        foreach ($ports as $type => $port) {
            $types[] = ['type'=>(string) $type, 'free'=>$port['free'], 'canWatch'=>$port['busy'] && !$port['free']];
        }
        ev_response(200, ['types'=>$types, 'watching'=>$query->fetchAll(PDO::FETCH_COLUMN), 'pushReady'=>(bool) $devices,
            'durationMinutes'=>EV_CONNECTOR_ALERT_DURATION_MINUTES, 'csrf'=>$_SESSION['csrf']]);
    }

    ev_csrf($input);
    $type = $input['type'] ?? null;
    $watch = $input['watch'] ?? null;
    if (!is_string($type) || !preg_match('/\A[^\p{Cc}]{1,120}\z/u', $type) || !is_bool($watch)) {
        ev_response(400, ['error'=>'Выберите тип разъёма.']);
    }
    $key = hash('sha256', $id."\0".$type, true);
    if (!$watch) {
        $db->prepare('DELETE FROM connector_alerts WHERE user_id=? AND target_key=?')->execute([$user['id'], $key]);
        ev_response(200, ['ok'=>true]);
    }
    if (!empty($ports[$type]['free'])) ev_response(409, ['error'=>'Разъём уже свободен.']);
    if (empty($ports[$type]['busy'])) ev_response(409, ['error'=>'Сейчас нет подтверждённых данных о занятости разъёма. Обновите карту.']);

    $db->beginTransaction();
    try {
        $db->prepare('SELECT id FROM users WHERE id=? FOR UPDATE')->execute([$user['id']]);
        $now = time();
        $db->prepare('DELETE FROM connector_alerts WHERE user_id=? AND expires_at<=?')->execute([$user['id'], $now]);
        $query = $db->prepare('SELECT COUNT(*), COALESCE(MAX(target_key=?),0) FROM connector_alerts WHERE user_id=?');
        $query->execute([$key, $user['id']]);
        [$count, $existing] = $query->fetch(PDO::FETCH_NUM);
        if (!$existing && $count >= 20) {
            $db->rollBack();
            ev_response(409, ['error'=>'Достигнут лимит из 20 активных подписок.']);
        }
        if (!$existing) {
            $expires = $now + 60 * EV_CONNECTOR_ALERT_DURATION_MINUTES;
            $db->prepare('INSERT INTO connector_alerts (user_id,target_key,network,station_id,connector_type,created_at,expires_at)
                VALUES (?,?,?,?,?,?,?)')->execute([$user['id'], $key, $parts[1], $id, $type, $now, $expires]);
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
    ev_response(200, ['ok'=>true]);
}
