<?php
define('EV_STATIONS_LIBRARY', true);
require __DIR__ . '/../public/api/stations.php';
$stations = ['Z' => null, 'A' => null];
$rows = [
    ['online' => true, 1 => 'Charging', 2 => 'Charging', '1_percentage' => '75', '2_percentage' => '0'],
    ['online' => true, 1 => 'Charging', '1_percentage' => '32'],
];
$frame = static fn ($data) => "event: updated data\r\ndata: " . json_encode($data) . "\r\n\r\n";
$stations = wewayParseStream($frame($rows) . $frame([$rows[1]]) . 'data: [', $stations);
assert(wewayPercentage($stations['Z'], 1, 'CHARGING', true) === 75.0);
assert(wewayPercentage($stations['Z'], 2, 'CHARGING', true) === 0.0);
assert(wewayPercentage($stations['A'], 1, 'CHARGING', true) === 32.0);
assert(wewayPercentage($stations['A'], 1, 'AVAILABLE', true) === null);
assert(wewayPercentage($stations['A'], 1, 'CHARGING', false) === null);
foreach (['', null, -1, 101, 'bad'] as $bad) {
    assert(wewayPercentage([1 => 'Charging', '1_percentage' => $bad], 1, 'CHARGING', true) === null);
}
$rows[1][1] = 'Finishing';
$rows[0]['online'] = false;
wewayEvent($rows, $stations);
assert(wewayPercentage($stations['A'], 1, 'CHARGING', true) === null);
assert(wewayPercentage($stations['Z'], 1, 'CHARGING', true) === null);
assert(wewayOrderCheck($stations, array_reverse($stations, true)));
assert(!wewayOrderCheck($stations, array_combine(array_reverse(array_keys($stations)), array_values($stations))));
assert(!wewayOrderCheck([], []));
echo "OK\n";
