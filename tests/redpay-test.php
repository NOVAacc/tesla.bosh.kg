<?php
declare(strict_types=1);
require_once __DIR__.'/../public/api/smart-search.php';
require_once __DIR__.'/../tools/collect-station-availability.php';

function redpay_check(bool $condition, string $label): void
{
    if (!$condition) throw new RuntimeException($label);
}

$now = time();
putenv('RP_TOKEN=fixture-only');
$statuses = ['available', 'occupied', 'charging', 'preparing', 'finishing', 'suspended',
    'reserved', 'faulted', 'unavailable', 'free'];
$ports = [];
foreach ($statuses as $index=>$status) {
    $ports[] = ['connector_number'=>$index + 1, 'connector_type'=>$index % 2 ? 'GBT' : 'GB/T',
        'status'=>$status, 'current_progress'=>match ($status) { 'occupied' => 0, 'charging' => '52', default => 101 }, 'power_kw'=>80, 'last_status_update'=>gmdate(DATE_ATOM, $now)];
}
$row = ['id'=>'st:1', 'display_code'=>'RP-1', 'power_capacity'=>80, 'connectors'=>$ports,
    'tariff'=>['price_per_kwh'=>14, 'currency'=>'KGS']];
$input = ['success'=>true, 'total'=>1, 'locations'=>[
    ['id'=>'loc:1', 'name'=>'Fixture', 'address'=>'Test', 'coordinates'=>['latitude'=>42.85, 'longitude'=>74.60],
        'stations'=>[$row, array_replace($row, ['id'=>'st:2'])], 'connectors_summary'=>['available'=>100]],
]];
$normalized = normalizeRedpay($input);
$withTestSite = $input;
$withTestSite['total']++;
$withTestSite['locations'][] = array_replace($input['locations'][0], [
    'id'=>'test-site', 'name'=>'Служебная - проверка оборудования',
]);
redpay_check(normalizeRedpay($withTestSite) === $normalized, 'Equipment test site affected the public catalog');
$withTestSite['locations'][1]['name'] = 'Служебная - проверка оборудования 2';
redpay_check(normalizeRedpay($withTestSite)['locationCount'] === 2, 'Excluded a different RedPay site');
$stations = $normalized['stations'];
$station = $stations[0];
$siteId = 'redpay:site:loc%3A1';
redpay_check($normalized['locationCount'] === 1 && $normalized['connectorCount'] === 20, 'Incorrect catalog totals');
redpay_check($station['availableConnectors'] === 1 && $station['occupiedConnectors'] === 6, 'Incorrect port counts');
redpay_check($station['supportedConnectorTypes'] === ['GB/T'], 'Connector aliases differ');
redpay_check($station['connectors'][0]['percentage'] === null, 'An idle port exposed SOC');
redpay_check($station['connectors'][1]['percentage'] === 0.0, 'Zero SOC was lost');
redpay_check($station['connectors'][2]['percentage'] === 52.0, 'Charging SOC was lost');
$row['connectors'][2]['current_progress'] = 101;
$invalid = $input;
$invalid['locations'][0]['stations'][0] = $row;
redpay_check(normalizeRedpay($invalid)['stations'][0]['connectors'][2]['percentage'] === null, 'Invalid SOC was published');
redpay_check($station['connectors'][0]['tariff']['amount'] === 14.0, 'Tariff missing');
redpay_check(count(array_unique(array_merge(...array_map(static fn ($s) => array_column($s['connectors'], 'id'), $stations)))) === 20, 'Duplicate connector IDs');
$duplicate = $input;
$duplicate['locations'][0]['stations'][0]['connectors'][] = $ports[0];
$deduplicated = normalizeRedpay($duplicate);
redpay_check($deduplicated === $normalized, 'Identical duplicate altered the catalog');
$duplicate['locations'][0]['stations'][0]['connectors'][] = array_replace($ports[0], ['status'=>'charging', 'current_progress'=>50]);
$duplicate['locations'][0]['stations'][0]['connectors'][] = $ports[0];
$deduplicated = normalizeRedpay($duplicate);
$ambiguous = $deduplicated['stations'][0]['connectors'][0];
redpay_check($deduplicated['connectorCount'] === 20, 'Conflicting duplicate changed connector count');
redpay_check($deduplicated['stations'][1] === $stations[1], 'Duplicate affected another station');
redpay_check($ambiguous['id'] === $station['connectors'][0]['id'] && $ambiguous['status'] === 'UNKNOWN'
    && !$ambiguous['available'] && $ambiguous['percentage'] === null && $ambiguous['lastStatusUpdate'] === null,
    'Conflicting duplicate exposed a live status');
$sites = groupSites($stations);
redpay_check(count($sites) === 1 && $sites[0]['id'] === $siteId && $sites[0]['availableConnectors'] === 2, 'Incorrect site grouping');
redpay_check(ev_alert_ports($stations, $siteId)['GB/T'] === ['free'=>true, 'busy'=>true], 'Alert lookup failed');
redpay_check(redpay_release_observed($stations, 'GB/T', $now - 1, $now), 'Fresh release not detected');
redpay_check(!redpay_release_observed($stations, 'GB/T', $now + 1, $now), 'Old release accepted');
$snapshot = $normalized + ['source'=>'live', 'updatedAt'=>gmdate(DATE_ATOM, $now)];
redpay_check(smart_snapshot_candidates('redpay', $snapshot, 300, $now)[0]['station']['id'] === $siteId, 'Smart Search lookup failed');
redpay_check(!smart_snapshot_candidates('redpay', $snapshot, 300, $now + 91), 'Smart Search accepted an old snapshot');
redpay_check(!smart_snapshot_candidates('redpay', $snapshot + ['error'=>'HTTP 429'], 300, $now), 'Smart Search accepted a failed snapshot');
redpay_check(ev_availability_sample($snapshot, $now, 'redpay')[0][1] === $siteId, 'Statistics grouping failed');
if (isset($argv[1])) {
    $fixture = normalizeRedpay(json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR));
    printf("RedPay upload: %d locations, %d stations, %d connectors\n",
        $fixture['locationCount'], count($fixture['stations']), $fixture['connectorCount']);
}
echo "RedPay tests passed\n";
