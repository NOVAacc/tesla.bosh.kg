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
    array_replace($station,['id'=>'spark:outside','lat'=>43.1]),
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
echo "Station availability tests passed\n";
