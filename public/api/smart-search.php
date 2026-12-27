<?php
declare(strict_types=1);
require_once __DIR__.'/account-bootstrap.php';
require_once __DIR__.'/connector-alerts.php';
define('EV_STATIONS_LIBRARY', true);
require_once __DIR__.'/stations.php';

const SMART_RADII = [1, 3, 5, 10, 20];

function smart_settings(PDO $db): array
{
    return $db->query('SELECT * FROM smart_search_settings WHERE id=1')->fetch();
}

function smart_catalog(): array
{
    $labels = ['spark'=>'SPARK', 'weway'=>'Weway', 'evion'=>'Evion', 'tazatok'=>'TazaTok', 'redpay'=>'RedPay'];
    $operators = [];
    $types = ['GB/T (DC)', 'GB/T (AC)', 'CCS2', 'NACS', 'Type 2', 'CHAdeMO', 'GB/T', 'Type 1'];
    $hidden = hiddenMapNetworks();
    foreach (EV_ALERT_CACHE_KEYS as $network=>$key) {
        if (in_array($network, $hidden, true)) continue;
        if ($network === 'redpay' && (!redpay_enabled() || redpay_token() === '')) continue;
        $snapshot = readCache(cachePath($key));
        $operators[$network] = $labels[$network] ?? $snapshot['stations'][0]['operator'] ?? $network;
        foreach ($snapshot['stations'] ?? [] as $station) {
            foreach (array_merge(array_column($station['connectors'] ?? [], 'type'), $station['supportedConnectorTypes'] ?? []) as $raw) {
                $type = ev_alert_connector_type((string) $raw);
                if ($type !== null && preg_match('/\A[^\p{Cc}]{1,120}\z/u', $type)) $types[] = $type;
            }
        }
    }
    return ['operators'=>$operators, 'types'=>array_values(array_unique($types)), 'radii'=>SMART_RADII];
}

function smart_distance(float $lat, float $lng, float $toLat, float $toLng): float
{
    $a = sin(deg2rad($toLat - $lat) / 2) ** 2
        + cos(deg2rad($lat)) * cos(deg2rad($toLat)) * sin(deg2rad($toLng - $lng) / 2) ** 2;
    return 6371 * 2 * asin(min(1, sqrt($a)));
}

function smart_candidates(array $networks, int $maxAge): array
{
    $candidates = [];
    foreach ($networks as $network) {
        if (!isset(EV_ALERT_CACHE_KEYS[$network])) continue;
        $snapshot = readCache(cachePath(EV_ALERT_CACHE_KEYS[$network]));
        array_push($candidates,...smart_snapshot_candidates($network,$snapshot,$maxAge,time()));
    }
    return $candidates;
}

function smart_snapshot_candidates(string $network, ?array $snapshot, int $maxAge, int $now): array
{
    if (!isset(EV_ALERT_CACHE_KEYS[$network])) return [];
    $candidates = [];
    if ($network === 'redpay') {
        if (!redpay_enabled() || redpay_token() === '') return [];
        $maxAge = min($maxAge, REDPAY_MAX_AGE);
    }
    $observed = ev_alert_observed_at($snapshot);
    if ($observed < $now - $maxAge || $observed > $now + 5) return [];
    $stations = in_array($network, ['spark', 'redpay'], true) ? groupSites($snapshot['stations']) : $snapshot['stations'];
    foreach ($stations as $station) {
        if (!is_numeric($station['lat'] ?? null) || !is_numeric($station['lng'] ?? null)
            || abs((float) $station['lat']) > 90 || abs((float) $station['lng']) > 180) continue;
        $free = [];
        foreach ($station['devices'] ?? [$station] as $device) {
            if (($device['active'] ?? true) === false || !empty($device['blocked'])) continue;
            foreach ($device['connectors'] ?? [] as $port) {
                $status = strtoupper((string) ($port['status'] ?? ''));
                $ocpp = strtoupper((string) ($port['ocppStatus'] ?? ''));
                if (($port['available'] ?? false) !== true || !empty($port['pending'])
                    || !in_array($status, ['AVAILABLE','FREE'], true)
                    || !in_array($ocpp, ['', 'AVAILABLE', 'FREE'], true)) continue;
                $type = ev_alert_connector_type((string) ($port['type'] ?? ''));
                if ($type === null) continue;
                $power = (float) ($port['powerKw'] ?? $device['powerKw'] ?? 0);
                $free[$type] = max($power, $free[$type] ?? 0);
            }
        }
        if ($free) $candidates[] = ['network'=>$network,'station'=>$station,'free'=>$free,'observed'=>$observed];
    }
    return $candidates;
}

function smart_find(array $candidates, array $criteria, ?float $lat, ?float $lng, ?string $target = null): ?array
{
    $best = null;
    foreach ($candidates as $candidate) {
        $station = $candidate['station'];
        if ((isset($criteria['radarStations']) && !in_array($station['id'], $criteria['radarStations'], true))
            || !in_array($candidate['network'], $criteria['operators'], true)
            || ($target !== null && $target !== $station['id'])) continue;
        $types = array_intersect_key($candidate['free'], array_fill_keys($criteria['types'], true));
        if (!$types) continue;
        $distance = $lat === null || $lng === null ? null : smart_distance($lat, $lng, (float) $station['lat'], (float) $station['lng']);
        if ($target === null && !isset($criteria['radarStations']) && ($distance > $criteria['radius'] || ($best && $distance >= $best['distance']))) continue;
        $type = array_key_first($types);
        $best = ['station'=>$station, 'network'=>$candidate['network'], 'type'=>$type,
            'power'=>$types[$type], 'distance'=>$distance, 'observed'=>$candidate['observed']];
        if (isset($criteria['radarStations'])) break;
    }
    return $best;
}

function smart_rate(PDO $db, string $key, int $limit): void
{
    $window = intdiv(time(), 60) * 60;
    $bucket = hash('sha256', $key, true);
    $db->prepare('INSERT INTO smart_search_rates VALUES (?,?,1) ON DUPLICATE KEY UPDATE hits=LEAST(hits+1,65535)')
        ->execute([$bucket,$window]);
    $query = $db->prepare('SELECT hits FROM smart_search_rates WHERE bucket=? AND window_start=?');
    $query->execute([$bucket,$window]);
    if ((int) $query->fetchColumn() > $limit) ev_response(429,['error'=>'Слишком много запросов. Повторите через минуту.']);
}

function smart_finish(PDO $db, string $condition, array $arguments, string $status): int
{
    $query = $db->prepare("UPDATE smart_searches SET status=?, finished_at=?, active_user_id=NULL, latitude=NULL, longitude=NULL
        WHERE status='waiting' AND ($condition)");
    $query->execute([$status,time(),...$arguments]);
    return $query->rowCount();
}

function smart_active(PDO $db, int $userId): ?array
{
    $query = $db->prepare('SELECT id,criteria,latitude,longitude,created_at,expires_at FROM smart_searches WHERE active_user_id=? AND expires_at>?');
    $query->execute([$userId,time()]);
    $row = $query->fetch();
    if (!$row) return null;
    return ['id'=>(string) $row['id'],'criteria'=>json_decode($row['criteria'],true),
        'coords'=>['lat'=>(float) $row['latitude'],'lng'=>(float) $row['longitude']],
        'started'=>(int) $row['created_at'],'expires'=>(int) $row['expires_at']];
}

function smart_validate(array $input, array $catalog): array
{
    $criteria = [];
    foreach (['types','operators'] as $key) {
        $options = $key === 'operators' ? array_keys($catalog[$key]) : $catalog[$key];
        $values = $input[$key] ?? null;
        if (!is_array($values) || !array_is_list($values) || !$values || count($values) > count($options)) {
            ev_response(422,['error'=>'Выберите разъёмы и зарядные компании.']);
        }
        foreach ($values as $value) {
            if (!is_string($value) || !in_array($value,$options,true)) ev_response(422,['error'=>'Обновите параметры поиска.']);
        }
        $criteria[$key] = array_values(array_unique($values));
    }
    $criteria['radius'] = $input['radius'] ?? null;
    if (!in_array($criteria['radius'],SMART_RADII,true)) ev_response(422,['error'=>'Выберите радиус поиска.']);
    foreach (['lat'=>90,'lng'=>180] as $key=>$limit) {
        $value = $input[$key] ?? null;
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || abs($value)>$limit) {
            ev_response(422,['error'=>'Не удалось определить ваше местоположение.']);
        }
    }
    return $criteria;
}

function smart_api(string $method): never
{
    $db = ev_db();
    $settings = smart_settings($db);
    $user = ev_user();
    $uid = (int) ($user['id'] ?? 0);
    $operation = $_GET['op'] ?? 'state';
    if ($method === 'GET') {
        if ($operation === 'result') {
            if (!$uid) ev_response(401,['error'=>'Войдите, чтобы открыть результат поиска.']);
            $id = filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$id) ev_response(422,['error'=>'Некорректный результат поиска.']);
            $query = $db->prepare("SELECT criteria,result FROM smart_searches WHERE id=? AND user_id=? AND status='found'");
            $query->execute([$id,$uid]);
            $row = $query->fetch();
            if (!$row) ev_response(404,['error'=>'Результат поиска недоступен.']);
            $criteria = json_decode($row['criteria'],true);
            $result = json_decode($row['result'],true);
            $network = $result['network'];
            session_write_close();
            $station = null;
            $match = null;
            if (isset(EV_ALERT_CACHE_KEYS[$network])) {
                $snapshot = loadStationProvider($network,55);
                $match = smart_find(smart_snapshot_candidates($network,$snapshot,90,time()),$criteria,null,null,$result['stationId']);
                $sites = in_array($network, ['spark', 'redpay'], true) ? groupSites($snapshot['stations']) : $snapshot['stations'];
                foreach ($sites as $site) {
                    if ($site['id'] === $result['stationId']) {
                        $station = $site;
                        break;
                    }
                }
            }
            ev_response(200,['available'=>(bool) $match,'station'=>$station,'result'=>$result,'criteria'=>$criteria]);
        }
        $active = $uid ? smart_active($db,$uid) : null;
        if ($operation === 'active') {
            $latest = null;
            if ($uid) {
                $query = $db->prepare("SELECT id FROM smart_searches WHERE user_id=? AND status='found' AND JSON_EXTRACT(criteria,'$.radarStations') IS NULL AND finished_at>=? ORDER BY id DESC LIMIT 1");
                $query->execute([$uid,time()-3600]);
                $latest = $query->fetchColumn();
            }
            ev_response(200,['active'=>$active,'latest'=>$latest ? (string) $latest : null]);
        }
        $vehicle = [];
        if ($uid) {
            $query = $db->prepare('SELECT connector FROM user_vehicles WHERE user_id=? ORDER BY is_primary DESC,id LIMIT 1');
            $query->execute([$uid]);
            $manual = $query->fetchColumn();
            $vehicle = $manual ? explode(',', $manual) : ev_tesla_connector_read($uid);
            $vehicle = array_map('ev_alert_connector_type',$vehicle);
            if (in_array('GB/T',$vehicle,true)) $vehicle = array_merge($vehicle,['GB/T (DC)','GB/T (AC)']);
        }
        ev_response(200,smart_catalog()+['enabled'=>(bool) $settings['enabled'],'radius'=>(int) $settings['radius_km'],
            'active'=>$active,'vehicle'=>$vehicle,'signedIn'=>(bool) $uid,'csrf'=>$_SESSION['csrf']]);
    }

    $input = ev_input();
    ev_csrf($input);
    session_write_close();
    smart_rate($db, $uid ? "user:$uid" : 'ip:'.($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 24);
    if ($operation === 'cancel') {
        if (!$uid) ev_response(401,['error'=>'Войдите в Кабинет.']);
        $id = $input['id'] ?? null;
        if (!is_string($id) || !preg_match('/\A[1-9][0-9]{0,18}\z/D',$id)) ev_response(422,['error'=>'Некорректный номер поиска.']);
        smart_finish($db,'expires_at<=? AND active_user_id=?',[time(),$uid],'expired');
        smart_finish($db,'active_user_id=? AND id=?',[$uid,$id],'cancelled');
        ev_response(200,['active'=>smart_active($db,$uid)]);
    }
    if ($operation !== 'start') ev_response(404,['error'=>'Неизвестное действие.']);
    if (!$settings['enabled']) ev_response(409,['error'=>'Умный поиск временно отключён.']);
    $criteria = smart_validate($input,smart_catalog());
    $match = smart_find(smart_candidates($criteria['operators'],300),$criteria,$input['lat'],$input['lng']);
    $now = time();
    $json = json_encode($criteria,JSON_THROW_ON_ERROR);
    $replacing = $input['replace'] ?? null;
    $db->beginTransaction();
    try {
        $current = $db->query('SELECT enabled,duration_minutes FROM smart_search_settings WHERE id=1 LOCK IN SHARE MODE')->fetch();
        if (!$current['enabled']) {
            $db->rollBack();
            ev_response(409,['error'=>'Умный поиск временно отключён.']);
        }
        $expires = $now + 60 * (int) $current['duration_minutes'];
        if ($uid) {
            $lock = $db->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');
            $lock->execute([$uid]);
            if (!$lock->fetchColumn()) {
                $db->rollBack();
                ev_response(401,['error'=>'Войдите в Кабинет.']);
            }
            smart_finish($db,'active_user_id=? AND expires_at<=?',[$uid,$now],'expired');
            $active = smart_active($db,$uid);
            if ($active && $replacing !== $active['id']) {
                $db->rollBack();
                ev_response(409,['active'=>$active,'error'=>'Уже идёт поиск. Заменить его?']);
            }
            if ($active) smart_finish($db,'active_user_id=? AND id=?',[$uid,$active['id']],'cancelled');
        }
        if ($match) {
            $db->prepare("INSERT INTO smart_searches (user_id,status,criteria,created_at,expires_at,finished_at)
                VALUES (?,'instant',?,?,?,?)")->execute([$uid ?: null,$json,$now,$now,$now]);
        } elseif ($uid) {
            $db->prepare("INSERT INTO smart_searches (user_id,active_user_id,status,criteria,latitude,longitude,created_at,expires_at)
                VALUES (?,?,'waiting',?,?,?,?,?)")->execute([$uid,$uid,$json,$input['lat'],$input['lng'],$now,$expires]);
        } else {
            $db->prepare("INSERT INTO smart_searches (status,criteria,created_at,expires_at,finished_at)
                VALUES ('no_match',?,?,?,?)")->execute([$json,$now,$now,$now]);
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
    ev_response(200,['active'=>$uid ? smart_active($db,$uid) : null,'match'=>$match,'signInRequired'=>!$uid && !$match]);
}
