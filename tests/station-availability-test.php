<?php
declare(strict_types=1);
require __DIR__.'/../tools/collect-station-availability.php';

function check(mixed $actual, mixed $expected): void {
    if ($actual !== $expected) throw new RuntimeException(var_export($actual, true));
}
$t = 3600 * 500000 + 600;
$port = fn ($type, $status, $available = false) => compact('type','status','available');
$station = ['id'=>'spark:first','lat'=>42.85,'lng'=>74.60,'active'=>true,'address'=>'',
    'connectors'=>[$port('CCS2','CHARGING'), $port('CCS2','AVAILABLE',true),
        $port('GB/T DC','CHARGING'), $port('Type 2','OFFLINE'), $port('CCS1','UNKNOWN'),
        $port('CHAdeMO','CHARGING'), $port('CHAdeMO','UNKNOWN'), $port('Tesla','FAULTED',true)]];
$s = ['source'=>'live','updatedAt'=>gmdate(DATE_ATOM,$t),'stations'=>[$station,
    array_replace($station,['id'=>'spark:outside','lat'=>45]),
    array_replace($station,['id'=>'spark:blocked','blocked'=>true]),
    array_replace($station,['id'=>'spark:inactive','active'=>false])]];
check(ev_availability_sample($s,$t+120), [
    [$t-600,'spark:first','CCS2',4,4],[$t-600,'spark:first','GB/T (DC)',4,0]]);
check(ev_availability_sample($s,$t+121), []);
check(ev_availability_sample($s,$t-1), []);
check(ev_availability_sample(array_replace($s,['source'=>'snapshot']),$t), []);
check(ev_availability_sample($s+['error'=>'provider down'],$t), []);
$s['stations'] = [array_replace($station,['id'=>'spark:a','address'=>'Same site','connectors'=>[$port('CCS2','CHARGING')]]),
    array_replace($station,['id'=>'spark:b','address'=>'same site','connectors'=>[$port('CCS2','AVAILABLE',true)]])];
check(ev_availability_sample($s,$t), [[$t-600,'spark:site:same site','CCS2',4,4]]);
$remote = array_replace($station, ['lat'=>40.52,'lng'=>72.8,'address'=>'', 'connectors'=>[$port('CCS2','AVAILABLE',true)]]);
$s['stations'] = [$remote];
check(ev_availability_sample($s,$t), [[$t-600,'spark:first','CCS2',4,4]]);
$s['stations'] = [
    array_replace($remote,['address'=>'Same site']),
    array_replace($remote,['id'=>'spark:other','address'=>'same site','lat'=>42.85]),
];
check(ev_availability_sample($s,$t), []);
$s['stations'] = [array_replace($remote, ['id'=>'charge24:12','connectors'=>[$port('CCS2','FREE',true)]])];
check(ev_availability_sample($s,$t,'charge24'), []);
foreach (['weway','evion','tazatok'] as $network) {
    $status = 'AVAILABLE';
    $s['stations'] = [array_replace($remote, ['id'=>"$network:12", 'connectors'=>[$port('CCS2',$status,true)]])];
    check(ev_availability_sample($s,$t,$network), [[$t-600,"$network:12",'CCS2',4,4]]);
    check(ev_availability_sample($s,$t), []);
    $s['stations'][0]['restricted'] = true;
    check(ev_availability_sample($s,$t,$network), []);
}
$s['stations'] = [array_replace($remote,['id'=>'evion:1','connectors'=>[$port('CCS2','CHARGING') + ['ocppStatus'=>'FAULTED']]])];
check(ev_availability_sample($s,$t,'evion'), []);
echo "Station availability tests passed\n";
$s['stations'] = [array_replace($remote, ['connectors'=>[
    $port('CCS2','AVAILABLE',true)+['id'=>'A'],
    $port('CCS2','BUSY')+['id'=>'B'],
    $port('CCS2','OFFLINE')+['id'=>'C'],
]])];
check(ev_availability_sample($s,$t), [
    [$t-600,'spark:first','CCS2',4,4],
    [$t-600,'spark:first','@["spark:first","A"]',4,4],
    [$t-600,'spark:first','@["spark:first","B"]',4,0],
]);
$s['stations'][0]['connectors'][] = $port('CCS2','BUSY')+['id'=>'A'];
check(count(ev_availability_sample($s,$t)), 2);
