<?php
declare(strict_types=1);

define('EV_STATIONS_LIBRARY', true);
require __DIR__ . '/public/api/stations.php';

function expectCharge(bool $condition, string $label): void
{
    if (!$condition) throw new RuntimeException($label);
}

putenv('EV_PRIVATE_ENV=/dev/null');
putenv('CHARGE24_AUTHORIZATION');
expectCharge(charge24Headers() === [], 'Guest request');
putenv('CHARGE24_AUTHORIZATION=Bearer fixture');
$point = ['id'=>'1', 'name'=>'Test', 'lat'=>42.8, 'lng'=>74.6, 'status'=>'active',
    'connectors'=>[['connectorId'=>1, 'status'=>'Available', 'data'=>['percentage'=>22]]]];
$page = ['documents'=>array_fill(0, 25, $point), 'checkpoint'=>['id'=>'25', 'updatedAt'=>100]];
$fetch = static function ($url, $query, $variables, $headers) use ($page, $point) {
    expectCharge($url === 'https://charge24.app/graphql', 'Endpoint');
    expectCharge($headers === ['Authorization: Bearer fixture'], 'Authorization on each page');
    if ($variables['checkpoint']['id'] === '0') return ['pullPoint'=>$page];
    expectCharge($variables['checkpoint'] === ['id'=>'25','updatedAt'=>100.0], 'Cursor');
    return ['pullPoint'=>['documents'=>[array_replace($point, ['id'=>'2','status'=>'off'])]]];
};
$points = chargeStations($fetch);
expectCharge(count($points) === 2 && $points[0]['availableConnectors'] === 1, 'Recovery');
expectCharge(!$points[1]['availableConnectors'] && $points[1]['connectors'][0]['percentage'] === null, 'Offline');
foreach ([null, $page['checkpoint']] as $cursor) {
    $page['checkpoint'] = $cursor;
    try {
        chargeStations(static fn()=>['pullPoint'=>$page]);
        throw new LogicException('Partial result accepted');
    } catch (RuntimeException $e) {
        expectCharge($e->getMessage() === 'Получен неполный список Charge24', 'Cursor rejection');
    }
}
$now = time();
expectCharge(isFresh(['checkedAt'=>$now-60, 'error'=>'failure', 'retryDelay'=>300], 30), 'Backoff');
expectCharge(!isFresh(['checkedAt'=>$now-301, 'error'=>'failure', 'retryDelay'=>300], 30), 'Retry');
$cache = ['stations'=>$points, 'updatedAt'=>gmdate(DATE_ATOM), 'error'=>'failure', 'source'=>'live'];
$snapshot = stationAvailabilitySnapshot('charge24', $cache);
expectCharge($snapshot['stations'][0]['connectors'][0]['status'] === 'UNKNOWN'
    && !$snapshot['stations'][0]['availableConnectors'], 'Stale availability');
putenv("CHARGE24_AUTHORIZATION=Bearer test\r\nX-Dummy: value");
try {
    charge24Headers();
    throw new LogicException('Unexpected multiline header');
} catch (RuntimeException $e) {
    expectCharge($e->getMessage() === 'Invalid Charge24 configuration', 'Header validation');
}
echo "Charge24 OK\n";
