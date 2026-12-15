<?php
require __DIR__ . '/../public/api/weway-soc.php';
$stations = ['A' => null, 'B' => null];
wewayEvent(['updated_data' => ['A' => ['1_percentage' => '75', '2_percentage' => '0']]], $stations);
wewayEvent(['updated_data' => ['1_percentage' => '99']], $stations);
assert($stations['B'] === null);
assert(wewayPercentage($stations['A'], 1, 'CHARGING', true) === 75.0);
assert(wewayPercentage($stations['A'], 2, 'CHARGING', true) === 0.0);
assert(wewayPercentage($stations['A'], 1, 'AVAILABLE', true) === null);
assert(wewayPercentage($stations['A'], 1, 'CHARGING', false) === null);
foreach (['', null, -1, 101, 'bad'] as $bad) {
    assert(wewayPercentage(['1_percentage' => $bad], 1, 'CHARGING', true) === null);
}
wewayEvent(['identity' => 'A', 'updated_data' => [1 => 'Finishing', '1_percentage' => 75]], $stations);
assert(wewayPercentage($stations['A'], 1, 'CHARGING', true) === null);
echo "OK\n";
