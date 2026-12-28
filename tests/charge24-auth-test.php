<?php
declare(strict_types=1);
define('EV_STATIONS_LIBRARY', true);
require_once __DIR__.'/../public/api/stations.php';
function retiredCheck(bool $ok): void { if (!$ok) throw new RuntimeException('Charge24 must remain disabled'); }
retiredCheck(chargeStations(static function () { throw new RuntimeException('Unexpected upstream request'); }) === []);
foreach ([loadStationProvider('charge24'), readMapStationProvider('charge24')] as $snapshot) {
    retiredCheck($snapshot['source'] === 'disabled' && $snapshot['stations'] === [] && $snapshot['error'] === null);
}
echo "Charge24 retirement checks passed\n";

$calls = [];
$rows = sparkRows(false, static function ($url, $query, $variables, $headers) use (&$calls): array {
    $page = $variables['page']['number'];
    $calls[] = $page;
    if (count($calls) === 1) throw new RuntimeException('temporary', 503);
    return ['ChargingStationsList'=>['count'=>2, 'rows'=>[['id'=>$page]]]];
});
if ($calls !== [1,1,2] || count($rows) !== 2) throw new RuntimeException('SPARK retry did not preserve complete pagination');
$calls = 0;
try {
    sparkRows(false, static function () use (&$calls): array {
        ++$calls;
        throw new RuntimeException('rate limited', 429);
    });
    throw new LogicException('Expected rate limit failure');
} catch (RuntimeException $error) {
    if ($error->getCode() !== 429 || $calls !== 1) throw $error;
}
try {
    sparkRows(false, static fn () => ['ChargingStationsList'=>['count'=>0,'rows'=>[]]]);
    throw new LogicException('Expected empty-catalog failure');
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'SPARK catalog unexpectedly empty') throw $error;
}
if (SPARK_CACHE_TTL !== 105) throw new RuntimeException('Unexpected SPARK TTL');
echo "SPARK pagination recovery checks passed\n";

$sample = ['schema_version'=>2,'received_at'=>gmdate('c',1700000000),'stations_in_response'=>1,
    'stations'=>[['id'=>7,'lat'=>42.8,'lng'=>74.6,'status'=>'active','private'=>'never-publish',
        'connectors'=>[['connectorId'=>1,'status'=>'Available','data'=>['name'=>'CCS2']],
                       ['connectorId'=>2,'status'=>'Charging','data'=>['name'=>'GB/T','percentage'=>64]]]]]];
$json = json_encode($sample);
$fresh = charge24MapSnapshot($json,1700000900);
$old = charge24MapSnapshot($json,1700000901);
if (($fresh['stations'][0]['availableConnectors']??null)!==1 ||
    $fresh['stations'][0]['connectors'][1]['percentage']!==64 ||
    str_contains(json_encode($fresh),'never-publish') ||
    $old['stations'][0]['availableConnectors']!==0 ||
    $old['stations'][0]['connectors'][1]['percentage']!==null ||
    charge24MapSnapshot('{',1700000000)['stations']!==[] ||
    charge24MapSnapshot(json_encode(['stations_in_response'=>2]+$sample),1700000000)['stations']!==[])
    throw new RuntimeException('Charge24 snapshot checks failed');
echo "Charge24 local snapshot checks passed\n";

require_once __DIR__.'/../tools/collect-station-availability.php';
$ports = ev_alert_ports($fresh['stations'], 'charge24:7');
if (empty($ports['GB/T']['busy']) || empty($ports['CCS2']['free'])
    || !ev_availability_sample($fresh, 1700000030, 'charge24')
    || ev_availability_sample($fresh, 1700000121, 'charge24')
    || ev_alert_observed_at($old, 'charge24') !== 0)
    throw new RuntimeException('Charge24 radar or history failed');
