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
