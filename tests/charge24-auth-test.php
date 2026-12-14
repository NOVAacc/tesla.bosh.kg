<?php
declare(strict_types=1);
define('EV_STATIONS_LIBRARY', true);
require_once __DIR__ . '/../public/api/stations.php';

function checkCharge24(bool $ok, string $case): void
{
    if (!$ok) throw new RuntimeException($case);
}

putenv('CHARGE24_API_TOKEN');
checkCharge24(charge24Headers() === [], 'unset');
putenv('CHARGE24_API_TOKEN=');
checkCharge24(charge24Headers() === [], 'empty');
putenv('CHARGE24_API_TOKEN=test.abc-123_4');
checkCharge24(charge24Headers() === ['Authorization: Bearer test.abc-123_4'], 'bearer');
foreach (["test\r\nX-Fake: test", 'Bearer test', 'test test'] as $invalid) {
    putenv('CHARGE24_API_TOKEN=' . $invalid);
    try {
        charge24Headers();
    } catch (RuntimeException $e) {
        checkCharge24(!str_contains($e->getMessage(), 'test'), 'secret in exception');
        continue;
    }
    throw new RuntimeException('Accepted malformed token');
}
putenv('CHARGE24_API_TOKEN');

$live = [
    'source' => 'live', 'updatedAt' => gmdate('c'), 'error' => null,
    'stations' => [[
        'id' => 'charge24:1', 'availableConnectors' => 1, 'occupiedConnectors' => 1,
        'connectors' => [
            ['available' => true, 'status' => 'AVAILABLE'],
            ['available' => false, 'status' => 'CHARGING', 'percentage' => 72],
        ],
    ]],
];
checkCharge24(stationAvailabilitySnapshot('charge24', $live) === $live, 'fresh');
foreach (['HTTP 401', 'HTTP 403', 'GraphQL 517', null] as $failure) {
    $cache = $live;
    $cache['error'] = $failure;
    if ($failure === null) $cache['updatedAt'] = gmdate('c', time() - 361);
    $snapshot = stationAvailabilitySnapshot('charge24', $cache);
    checkCharge24($snapshot['source'] === 'cache' && $snapshot['error'] === 'Данные временно недоступны', 'public metadata');
    $station = $snapshot['stations'][0];
    checkCharge24($station['id'] === 'charge24:1' && count($station['connectors']) === 2, 'retain location');
    checkCharge24($station['availableConnectors'] === 0 && $station['occupiedConnectors'] === 0, 'counts');
    foreach ($station['connectors'] as $port) {
        checkCharge24($port['available'] === false && $port['status'] === 'UNKNOWN'
            && $port['ocppStatus'] === 'UNKNOWN' && $port['percentage'] === null, 'stale status');
    }
}
$url = 'https://charge24.app/graphql';
$success = '{"data":{"pullPoint":{"documents":[]}}}';
checkCharge24(stationGraphqlResponse($url, 200, $success)['pullPoint']['documents'] === [], 'success');
foreach ([
    [401, 'private-test', 401],
    [403, 'private-test', 403],
    [200, '{"data":{"pullPoint":{}},"errors":[{"message":"private-test","extensions":{"code":517}}]}', 517],
] as [$http, $body, $expected]) {
    // Use a unique test key, never the production Charge24 cache.
    $key = 'test-charge24-' . bin2hex(random_bytes(8));
    $path = cachePath($key);
    try {
        file_put_contents($path, json_encode($live + ['checkedAt' => 0], JSON_THROW_ON_ERROR));
        $observed = null;
        loadCached($key, static function () use ($url, $http, $body, &$observed): array {
            try {
                return stationGraphqlResponse($url, $http, $body);
            } catch (RuntimeException $e) {
                $observed = $e->getCode();
                throw $e;
            }
        });
        checkCharge24($observed === $expected, 'upstream error code');
        $saved = readCache($path);
        checkCharge24(!str_contains(json_encode($saved), 'private-test'), 'response leak');
        $map = stationAvailabilitySnapshot('charge24', $saved);
        checkCharge24($map['stations'][0]['connectors'][0]['status'] === 'UNKNOWN'
            && $map['stations'][0]['availableConnectors'] === 0, 'cached failure on map');
    } finally {
        @unlink($path);
        @unlink($path . '.lock');
    }
}
echo "Charge24 offline tests passed\n";
