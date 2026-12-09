<?php
declare(strict_types=1);
require_once __DIR__.'/smart-search.php';

function smart_admin_save(PDO $db, array $form): void
{
    if (isset($form['cancel'])) {
        $id = filter_var($form['cancel'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$id) throw new InvalidArgumentException('Некорректный номер поиска.');
        smart_finish($db,'id=? AND expires_at<=?',[$id,time()],'expired');
        smart_finish($db,'id=?',[$id],'cancelled');
        return;
    }
    $duration = filter_var($form['duration'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>180]]);
    $interval = filter_var($form['interval'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>5]]);
    $radius = filter_var($form['radius'] ?? null,FILTER_VALIDATE_INT);
    if (!$duration || !$interval || !in_array($radius,SMART_RADII,true)) {
        throw new InvalidArgumentException('Проверьте продолжительность, интервал и радиус.');
    }
    $enabled = ($form['enabled'] ?? '') === '1';
    $db->beginTransaction();
    try {
        $db->prepare('UPDATE smart_search_settings SET enabled=?,duration_minutes=?,radius_km=?,interval_minutes=?,checked_at=0 WHERE id=1')
            ->execute([(int) $enabled,$duration,$radius,$interval]);
        if (!$enabled) {
            smart_finish($db,'expires_at<=?',[time()],'expired');
            smart_finish($db,'1=1',[],'cancelled');
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function smart_admin_metrics(PDO $db): array
{
    $counts = $db->query("SELECT COUNT(*) AS total,
        SUM(status='waiting' AND expires_at>UNIX_TIMESTAMP()) AS running,
        SUM(status='instant') AS instant, SUM(status='found') AS found,
        SUM(status='cancelled') AS cancelled,
        SUM(status='expired' OR (status='waiting' AND expires_at<=UNIX_TIMESTAMP())) AS expired,
        AVG(CASE WHEN status='found' THEN finished_at-created_at END) AS wait_seconds
        FROM smart_searches WHERE JSON_EXTRACT(criteria,'$.radarStations') IS NULL")->fetch();
    $sent = $db->query("SELECT COUNT(*) FROM smart_searches s
        WHERE JSON_EXTRACT(s.criteria,'$.radarStations') IS NULL
        AND EXISTS (SELECT 1 FROM push_campaign_deliveries d WHERE d.campaign_id=s.campaign_id AND d.status='accepted')")->fetchColumn();
    $success = (int) $counts['instant'] + (int) $counts['found'];
    $completed = (int) $counts['total'] - (int) $counts['running'];
    $metrics = [
        'Всего запусков'=>(int) $counts['total'], 'Активных'=>(int) $counts['running'],
        'Успешных'=>$success, 'Найдено сразу'=>(int) $counts['instant'], 'Найдено после ожидания'=>(int) $counts['found'],
        'Отменено'=>(int) $counts['cancelled'], 'Истекло'=>(int) $counts['expired'],
        'Успешных среди завершённых'=>$completed ? number_format($success*100/$completed,1,',',' ').' %' : '—',
        'Среднее ожидание успешного фонового поиска'=>$counts['wait_seconds'] !== null ? number_format((float) $counts['wait_seconds']/60,1,',',' ').' мин' : '—',
        'Поисков с отправленным push'=>(int) $sent,
    ];
    $popular = ['types'=>[], 'operators'=>[], 'radius'=>[]];
    $rows = $db->query("SELECT CAST(criteria AS CHAR) AS criteria, COUNT(*) AS uses_count FROM smart_searches
        WHERE JSON_EXTRACT(criteria,'$.radarStations') IS NULL GROUP BY CAST(criteria AS CHAR)");
    foreach ($rows as $row) {
        $criteria = json_decode($row['criteria'],true);
        foreach ($popular as $key=>&$frequencies) {
            foreach ((array) $criteria[$key] as $choice) $frequencies[$choice] = ($frequencies[$choice] ?? 0)+(int) $row['uses_count'];
        }
        unset($frequencies);
    }
    foreach ($popular as &$frequencies) {
        arsort($frequencies);
        $frequencies = array_slice($frequencies,0,10,true);
    }
    return [$metrics,$popular];
}
