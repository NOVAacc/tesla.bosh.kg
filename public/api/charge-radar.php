<?php
declare(strict_types=1);
require_once __DIR__.'/smart-search.php';
require_once __DIR__.'/finik-storage.php';

function radar_stations(): array
{
    $stations = [];
    foreach (EV_ALERT_CACHE_KEYS as $network => $key) {
        $snapshot = readCache(cachePath($key));
        $rows = $snapshot['stations'] ?? [];
        if ($network === 'spark') $rows = groupSites($rows);
        foreach ($rows as $station) {
            $stations[$station['id']] = [
                'id'=>$station['id'], 'network'=>$network, 'name'=>$station['name'] ?? $station['id'],
                'operator'=>$station['operator'] ?? $network, 'address'=>$station['address'] ?? '',
            ];
        }
    }
    return $stations;
}

function radar_active(PDO $db, int $owner): ?array
{
    $query = $db->prepare("SELECT id,criteria,expires_at FROM smart_searches WHERE user_id=? AND status='waiting'
        AND expires_at>? AND JSON_EXTRACT(criteria,'$.radarStations') IS NOT NULL ORDER BY id DESC LIMIT 1");
    $query->execute([$owner,time()]);
    $row = $query->fetch();
    return $row ? ['id'=>(string)$row['id'], 'criteria'=>json_decode($row['criteria'],true),
        'expires'=>(int)$row['expires_at']] : null;
}

function radar_api(string $method): never
{
    $owner = (int)ev_require_user()['id'];
    $db = ev_db();
    $payment = finik_pilot_service_payment($db,$owner);
    $accessExpires = (int)($payment['access_expires'] ?? 0);
    $hasAccess = ($payment['status'] ?? '') === 'paid' && $accessExpires > time();
    $op = $_GET['op'] ?? 'state';
    if ($method === 'GET' && $op === 'active') ev_response(200,['active'=>radar_active($db,$owner)]);
    if ($method === 'GET') {
        if (!$hasAccess) ev_response(403,['error'=>'Подключите «Радар зарядок» в кабинете.']);
        $query = $db->prepare("SELECT criteria FROM smart_searches WHERE user_id=?
            AND JSON_EXTRACT(criteria,'$.radarStations') IS NOT NULL ORDER BY id DESC LIMIT 1");
        $query->execute([$owner]);
        $last = $query->fetchColumn();
        ev_response(200,['stations'=>array_values(radar_stations()),'types'=>smart_catalog()['types'],
            'active'=>radar_active($db,$owner),'last'=>$last ? json_decode($last,true) : null]);
    }
    $input = ev_input();
    ev_csrf($input);
    session_write_close();
    smart_rate($db,"radar:$owner",24);
    if ($op === 'cancel') {
        $id = $input['id'] ?? null;
        if (!is_string($id) || !preg_match('/\A[1-9][0-9]{0,18}\z/D',$id)) ev_response(422,['error'=>'Некорректный номер запуска.']);
        smart_finish($db,"user_id=? AND id=? AND expires_at>? AND JSON_EXTRACT(criteria,'$.radarStations') IS NOT NULL",
            [$owner,$id,time()],'cancelled');
        ev_response(200,['active'=>radar_active($db,$owner)]);
    }
    if ($op !== 'start') ev_response(404,['error'=>'Неизвестное действие.']);
    if (!$hasAccess) ev_response(403,['error'=>'Срок доступа к радару истёк.']);
    $stations = radar_stations();
    $catalog = smart_catalog()['types'];
    $ids = $input['stationIds'] ?? null;
    $types = $input['types'] ?? null;
    if (!is_array($ids) || !array_is_list($ids) || count($ids) < 1 || count($ids) > 10
        || !is_array($types) || !array_is_list($types) || count($types) < 1 || count($types) > count($catalog)) {
        ev_response(422,['error'=>'Выберите от 1 до 10 станций и подходящие разъёмы.']);
    }
    $operators = [];
    foreach ($ids as $id) {
        if (!is_string($id) || !isset($stations[$id])) ev_response(422,['error'=>'Обновите список станций.']);
        $operators[$stations[$id]['network']] = true;
    }
    foreach ($types as $type) {
        if (!is_string($type) || !in_array($type,$catalog,true)) ev_response(422,['error'=>'Обновите список разъёмов.']);
    }
    $criteria = ['radarStations'=>array_values(array_unique($ids)),
        'operators'=>array_keys($operators),'types'=>array_values(array_unique($types))];
    $db->beginTransaction();
    try {
        $enabled = $db->query('SELECT enabled FROM smart_search_settings WHERE id=1 LOCK IN SHARE MODE')->fetchColumn();
        $lock = $db->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');
        $lock->execute([$owner]);
        if (!$enabled || !$lock->fetchColumn() || $accessExpires <= time()) {
            $db->rollBack();
            ev_response(409,['error'=>'Радар временно недоступен.']);
        }
        if (radar_active($db,$owner)) {
            $db->rollBack();
            ev_response(409,['error'=>'Радар уже запущен.']);
        }
        $now = time();
        $db->prepare("INSERT INTO smart_searches (user_id,status,criteria,created_at,expires_at)
            VALUES (?,'waiting',?,?,?)")->execute([$owner,json_encode($criteria,JSON_THROW_ON_ERROR),
            $now,min($now+1800,$accessExpires)]);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
    ev_response(200,['active'=>radar_active($db,$owner)]);
}
