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
