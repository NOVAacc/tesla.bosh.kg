<?php
declare(strict_types=1);
require __DIR__.'/share-settings.php';
require_once __DIR__.'/../public/api/smart-search.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$now = time();
$free = ['type'=>'GBT_DC','status'=>'AVAILABLE','available'=>true,'powerKw'=>120];
$station = static function (string $id, float $lat, array $port, array $extra = []): array {
    return $extra + ['id'=>$id,'name'=>$id,'address'=>$id,'lat'=>$lat,'lng'=>74.6,
        'connectors'=>[$port],'supportedConnectorTypes'=>[$port['type']],'availableConnectors'=>1,'totalConnectors'=>1];
};
$origin = 42.8;
$rows = [
    $station('spark:fault',42.8001,['ocppStatus'=>'FAULTED'] + $free),
    $station('spark:blocked',42.8002,$free,['blocked'=>true]),
    $station('spark:unknown',42.8003,['status'=>'UNKNOWN'] + $free),
    $station('spark:pending',42.8004,['pending'=>true] + $free),
    $station('spark:ac',42.8005,['type'=>'GBT_AC'] + $free),
    $station('spark:inactive',42.8006,$free,['active'=>false]),
    $station('spark:closest',42.801,$free),
    $station('spark:farther',42.818,['type'=>'CCS2'] + $free),
];
$live = ['source'=>'live','updatedAt'=>gmdate(DATE_ATOM,$now),'stations'=>$rows];
$candidates = smart_snapshot_candidates('spark',$live,90,$now);
expect(count($candidates) === 3,'Only fresh, available, healthy connectors may be matched');
expect(!smart_snapshot_candidates('spark',$live,90,$now+91),'Expired observations must be ignored');
expect(!smart_snapshot_candidates('spark',['error'=>'offline']+$live,90,$now),'Provider outages must be ignored');
expect(!smart_snapshot_candidates('spark',['source'=>'snapshot']+$live,90,$now),'Snapshots must be ignored');
expect(!smart_snapshot_candidates('charge24',
    ['stations'=>[$station('charge24:retired',42.8007,['type'=>'CCS2','status'=>'FREE']+$free)]]+$live,90,$now), 'Retired Charge24 cannot match even with fresh cache');
$candidates = array_merge($candidates,smart_snapshot_candidates('weway',
    ['stations'=>[$station('weway:closer',42.8008,['type'=>'CCS2','status'=>'FREE']+$free)]]+$live,90,$now));
$criteria = ['types'=>['GB/T (DC)','CCS2'],'operators'=>['spark','weway'],'radius'=>3];
$match = smart_find($candidates,$criteria,$origin,74.6);
expect($match['station']['id'] === 'weway:closer','Closest eligible station wins across multiple operators and types');
$criteria['operators'] = ['spark'];
$match = smart_find($candidates,$criteria,$origin,74.6);
expect($match['station']['id'] === 'spark:site:spark:closest' && $match['type'] === 'GB/T (DC)','Match grouped SPARK sites and their exact connector');
$criteria['types'] = ['CCS2'];
$criteria['radius'] = 1;
expect(!smart_find($candidates,$criteria,$origin,74.6),'Exclude stations outside the requested radius');
foreach (SMART_RADII as $radius) {
    $criteria['radius'] = $radius;
    $near = $station('spark:near', $origin + ($radius-.05)/111.195, ['type'=>'CCS2']+$free);
    $far = $station('spark:far', $origin + ($radius+.05)/111.195, ['type'=>'CCS2']+$free);
    $boundary = smart_snapshot_candidates('spark',['stations'=>[$near,$far]]+$live,90,$now);
    expect(smart_find($boundary,$criteria,$origin,74.6)['station']['id'] === 'spark:site:spark:near','Include a station just within '.$radius.' km');
    expect(!smart_find([$boundary[1]],$criteria,$origin,74.6),'Exclude a station just outside '.$radius.' km');
}
expect(!smart_find($candidates,$criteria,null,null,'spark:site:spark:closest'),'A reopened result must still have a selected connector free');
expect(smart_find($candidates,$criteria,null,null,'spark:site:spark:farther') !== null,'Revalidate a result without requiring GPS again');
$radar = ['operators'=>['spark','weway'],'types'=>['CCS2'],'radarStations'=>['spark:site:spark:farther']];
expect(smart_find($candidates,$radar,null,null)['station']['id'] === 'spark:site:spark:farther',
    'Radar only matches selected stations and does not require geolocation');
expect(!smart_find($candidates,$radar,null,null,'weway:closer'), 'Radar cannot reopen an unselected station');
echo "Smart search matching checks passed\n";
