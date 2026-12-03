<?php
declare(strict_types=1);
require_once __DIR__.'/../public/api/connector-alerts.php';

$stations = [
    ['id'=>'spark:1', 'address'=>'Abay 1', 'connectors'=>[
        ['type'=>'C_CCS2', 'status'=>'OCCUPIED', 'available'=>false],
        ['type'=>'GBT_DC', 'status'=>'PREPARING', 'available'=>false],
        ['type'=>'GB/T (AC)', 'status'=>'AVAILABLE', 'available'=>true],
    ]],
    ['id'=>'spark:2', 'address'=>'Abay 1', 'blocked'=>true, 'connectors'=>[
        ['type'=>'CCS2', 'status'=>'AVAILABLE', 'available'=>true],
    ]],
    ['id'=>'spark:3', 'address'=>'Abay 2', 'connectors'=>[
        ['type'=>'CCS2', 'status'=>'AVAILABLE', 'available'=>true],
    ]],
];
$id = 'spark:site:abay 1';
$ports = ev_alert_ports($stations, $id);
if ($ports['CCS2'] !== ['free'=>false, 'busy'=>true] ||
    $ports['GB/T (DC)']['free'] || !$ports['GB/T (AC)']['free']) {
    throw new RuntimeException('Availability leaked across stations, blocked devices, or connector types');
}
$stations[1]['blocked'] = false;
if (!ev_alert_ports($stations, $id)['CCS2']['free'] || ev_alert_ports($stations, 'spark:1')['CCS2']['free']) {
    throw new RuntimeException('SPARK site aggregation must keep exact device lookups separate');
}

$live = ['source'=>'live', 'updatedAt'=>'2026-12-03T12:00:00Z'];
if (!ev_alert_observed_at($live) || ev_alert_observed_at($live + ['error'=>'temporary']) ||
    ev_alert_observed_at(['source'=>'snapshot'] + $live)) {
    throw new RuntimeException('Only successful live observations may trigger an alert');
}
echo "Connector alert checks passed\n";
