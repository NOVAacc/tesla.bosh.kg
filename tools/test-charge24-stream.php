<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/charge24-stream.php';
function stationWithConnectors(array $station, array $ports): array {
    return $station + ['connectors'=>$ports, 'totalConnectors'=>count($ports),
        'availableConnectors'=>count(array_filter($ports, static fn($p) => $p['available']))];
}
function clearStationAvailability(array $stations): array {
    foreach ($stations as &$station) {
        foreach ($station['connectors'] as &$p) {
            $p['available']=false; $p['status']='UNKNOWN'; $p['percentage']=null;
        }
        unset($p);
        $station['availableConnectors']=0;
    }
    unset($station);
    return $stations;
}
function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
$now=1797320666000;
$base=['stations'=>[['id'=>'charge24:untouched','connectors'=>[]]],'source'=>'cache','error'=>'Unavailable'];
$row=['id'=>'927','name'=>'Test','lat'=>42.84,'lng'=>74.56,'isOpen'=>true,'status'=>'active','updatedAt'=>$now-100,
    'data'=>['countryCode'=>'KG','tariffPower'=>480,'tariffPrice'=>13.5],
    'connectors'=>[
        ['connectorId'=>1,'status'=>'Charging','data'=>['name'=>'GBT','percentage'=>99]],
        ['connectorId'=>2,'status'=>'Preparing','data'=>['name'=>'GBT','percentage'=>0]],
        ['connectorId'=>3,'status'=>'Available','data'=>['name'=>'CCS2','percentage'=>0]],
    ]];
$record=static fn(array $row)=>['row'=>$row,'observedAt'=>$now];
$result=charge24ApplyStream($base,[$record($row)],$now);
check(count($result['stations'])===2,'Partial update removed catalog entries');
$point=$result['stations'][1];
check($point['availableConnectors']===1,'Preparing must not be free');
check($point['connectors'][0]['percentage']===99.0,'Charging percentage missing');
check($point['connectors'][1]['percentage']===null && $point['connectors'][2]['percentage']===null,'Noncharging percentage exposed');
check($result['error']==='Unavailable' && $result['stream']['partial']===true,'Partial stream must not hide HTTP outage');
$offline=charge24ApplyStream($base,[$record(array_replace($row,['isOpen'=>false]))],$now);
check($offline['stations'][1]['availableConnectors']===0,'Offline point marked free');
$expired=charge24ApplyStream($base,[$record($row)],$now+360001);
check(count($expired['stations'])===1,'Expired row accepted');
$deleted=charge24ApplyStream($result,[$record(array_replace($row,['deleted'=>true]))],$now);
check($deleted['stations'][1]['active']===false && $deleted['stations'][1]['availableConnectors']===0,'Deleted point marked active');
echo "PHP stream overlay: all checks passed\n";
