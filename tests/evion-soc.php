<?php
declare(strict_types=1);
define('EV_STATIONS_LIBRARY', true);
require __DIR__ . '/../public/api/stations.php';

function expectEvion(array $actual, array $expected): void
{
    if ($actual !== $expected) throw new RuntimeException('EVION SOC match failed');
}

$location = ['_id'=>'catalog-location', 'name'=>'Station A', 'address'=>'Address A'];
$port = ['_id'=>'catalog-port', 'standard'=>'GBT_DC'];
$block = ['physicalReference'=>'EV-01', 'connectors'=>[$port]];
$rows = [$location + ['evses'=>[$block]]];
$session = [
    'completed'=>false, 'soc'=>72,
    'location'=>['_id'=>'session-location', 'name'=>'Station A', 'address'=>'Address A'],
    'evse'=>['physicalReference'=>'EV-01'],
    'chargePoint'=>['physicalReference'=>'EV-01'],
    'connector'=>['_id'=>'session-port', 'standard'=>'GBT_DC', 'sequentialNumber'=>1],
];
$id = 'catalog-location:catalog-port';
expectEvion(evionMatchPercentages($rows, [$session]), [$id=>72.0]);
expectEvion(evionMatchPercentages($rows, [array_replace($session, ['soc'=>0])]), [$id=>0.0]);
expectEvion(evionMatchPercentages($rows, [array_replace($session, ['soc'=>null, 'socEnd'=>100])]), [$id=>100.0]);
foreach ([null, -1, 101, 'invalid'] as $bad) {
    expectEvion(evionMatchPercentages($rows, [array_replace($session, ['soc'=>$bad])]), []);
}
expectEvion(evionMatchPercentages($rows, [array_replace($session, ['completed'=>true])]), []);
expectEvion(evionMatchPercentages($rows, [$session, array_replace($session, ['soc'=>80])]), []);
expectEvion(evionMatchPercentages($rows, [$session, array_replace($session, ['soc'=>null])]), []);
expectEvion(evionMatchPercentages($rows, [array_replace($session, ['chargePoint'=>['physicalReference'=>'EV-02']])]), []);
expectEvion(evionMatchPercentages($rows, [array_replace($session, ['location'=>['_id'=>'different', 'name'=>'Station A', 'address'=>'Address B']])]), []);
expectEvion(evionMatchPercentages($rows, [array_replace($session, ['connector'=>['_id'=>'different', 'standard'=>'CCS2']])]), []);

$ambiguous = [$location + ['evses'=>[array_replace($block, ['connectors'=>[$port, ['_id'=>'second-port', 'standard'=>'GBT_DC']]])]]];
expectEvion(evionMatchPercentages($ambiguous, [$session]), []);
$direct = array_replace($session, ['location'=>$location, 'connector'=>$port]);
expectEvion(evionMatchPercentages($ambiguous, [$direct]), [$id=>72.0]);

$mixed = [$location + ['evses'=>[array_replace($block, ['connectors'=>[$port, ['_id'=>'second-port', 'standard'=>'CCS2']]])]]];
expectEvion(evionMatchPercentages($mixed, [$session]), [$id=>72.0]);
echo "EVION SOC fixtures OK\n";
