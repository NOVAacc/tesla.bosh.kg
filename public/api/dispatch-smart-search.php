<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/smart-search.php';
require_once __DIR__.'/push-campaigns.php';

function smart_queue_result(PDO $db, array $search, array $match, array $platforms): void
{
    $station = $match['station'];
    $result = ['stationId'=>$station['id'],'network'=>$match['network'],
        'station'=>array_intersect_key($station,array_flip(['id','operator','name','address','lat','lng']))];
    $radar = $match['distance'] === null;
    $distance = $radar ? '' : ' · '.number_format($match['distance'],1,',',' ').' км по прямой';
    $power = $match['power'] > 0 ? ' · '.$match['power'].' кВт' : '';
    $title = $radar ? 'Радар зарядок: разъём свободен' : 'Найдена свободная зарядка!';
    $body = $station['operator'].$distance."\n".$match['type'].$power
        ."\nПодходящий разъём свободен. Откройте станцию, чтобы построить маршрут.";
    $body = mb_substr($body,0,255);
    $db->beginTransaction();
    try {
        $enabled = $db->query('SELECT enabled FROM smart_search_settings WHERE id=1 LOCK IN SHARE MODE')->fetchColumn();
        $userLock = $db->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');
        $userLock->execute([$search['user_id']]);
        if (!$enabled || !$userLock->fetchColumn()) {
            $db->rollBack();
            return;
        }
        $now = time();
        $updated = $db->prepare("UPDATE smart_searches SET status='found', finished_at=?, result=?,
            active_user_id=NULL, latitude=NULL, longitude=NULL WHERE id=? AND status='waiting' AND expires_at>?");
        $updated->execute([$now,json_encode($result,JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),$search['id'],$now]);
        if ($updated->rowCount()) {
            $user = (int) $search['user_id'];
            $db->prepare('INSERT INTO user_notifications (user_id,event_key,title,body) VALUES (?,?,?,?)')
                ->execute([$user,'smart:'.$search['id'],$title,$body]);
            $devices = ev_alert_devices($db,$user,$platforms);
            if ($devices) {
                $db->prepare('INSERT INTO push_campaigns (request_key,title,body,platforms,expires_at) VALUES (?,?,?,?,?)')
                    ->execute([bin2hex(random_bytes(16)),$title,$body,implode(',',array_unique(array_column($devices,0))),$now+300]);
                $campaign = (int) $db->lastInsertId();
                $db->prepare('UPDATE smart_searches SET campaign_id=? WHERE id=?')->execute([$campaign,$search['id']]);
                $delivery = $db->prepare('INSERT INTO push_campaign_deliveries (campaign_id,platform,token,user_id) VALUES (?,?,?,?)');
                foreach ($devices as [$platform,$token]) $delivery->execute([$campaign,$platform,$token,$user]);
            }
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

$db = ev_db();
if (in_array('--check',$argv,true)) {
    smart_settings($db);
    $db->query('SELECT campaign_id FROM smart_searches LIMIT 0');
    $db->query('SELECT hits FROM smart_search_rates LIMIT 0');
    exit;
}
if ((int) $db->query("SELECT GET_LOCK('bosh_smart_search',0)")->fetchColumn() !== 1) exit;
try {
    $now = time();
    smart_finish($db,'expires_at<=?',[$now],'expired');
    $db->prepare('DELETE FROM smart_search_rates WHERE window_start<?')->execute([$now-120]);
    $settings = smart_settings($db);
    if (!$settings['enabled'] || $now - (int) $settings['checked_at'] < 60 * (int) $settings['interval_minutes'] - 5) return;
    $searches = $db->query("SELECT id,user_id,criteria,latitude,longitude FROM smart_searches WHERE status='waiting' ORDER BY id")->fetchAll();
    if (!$searches) return;
    $networks = [];
    foreach ($searches as $search) $networks += array_fill_keys(json_decode($search['criteria'],true)['operators'], true);
    $ttl = 60 * (int) $settings['interval_minutes'];
    $db->prepare('UPDATE smart_search_settings SET checked_at=? WHERE id=1')->execute([$now]);
    foreach (array_keys($networks) as $network) {
        if (isset(EV_ALERT_CACHE_KEYS[$network])) loadStationProvider($network, max(55,$ttl-5));
    }
    if (!smart_settings($db)['enabled']) return;
    $candidates = smart_candidates(array_keys($networks), min(300,$ttl+30));
    $platforms = array_keys(ev_push_platforms_available());
    $verifiedNetworks = [];
    foreach ($searches as $search) {
        $criteria = json_decode($search['criteria'],true);
        $radar = isset($criteria['radarStations']);
        $lat = $radar ? null : (float) $search['latitude'];
        $lng = $radar ? null : (float) $search['longitude'];
        $match = smart_find($candidates,$criteria,$lat,$lng);
        if (!$match) continue;
        $network = $match['network'];
        $verifiedNetworks[$network] ??= smart_candidates([$network],min(300,$ttl+30));
        $verified = smart_find($verifiedNetworks[$network],
            $criteria,$lat,$lng,$match['station']['id']);
        if (!$verified || $verified['observed'] < time()-min(300,$ttl+30) || (!$radar && $verified['distance'] > $criteria['radius'])) continue;
        try {
            smart_queue_result($db,$search,$verified,$platforms);
        } catch (Throwable $error) {
            error_log('Smart search queue failed for search '.$search['id']);
        }
    }
} finally {
    $db->query("SELECT RELEASE_LOCK('bosh_smart_search')");
}
