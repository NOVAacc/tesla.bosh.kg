<?php
declare(strict_types=1);
ini_set('display_errors', '0');
require_once __DIR__ . '/station-cache.php';
require_once __DIR__ . '/charge24-stream.php';
require_once __DIR__ . '/redpay.php';

function graphql(string $url, string $query, array $variables, array $headers = []): array
{
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['query' => $query, 'variables' => $variables], JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'Accept: application/json'], $headers),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 8,
    ]);
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    return stationGraphqlResponse($url, $status, $body);
}

function stationGraphqlResponse(string $url, int $status, string|false $body): array
{
    if ($body === false || $status !== 200) {
        throw new RuntimeException("Ошибка подключения (HTTP $status)", $status);
    }
    $result = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    if (!empty($result['errors']) || !is_array($result['data'] ?? null)) {
        if ($url === 'https://charge24.app/graphql') {
            $code = $result['errors'][0]['extensions']['code'] ?? null;
            error_log('Charge24 pullPoint GraphQL code=' . (is_numeric($code) ? (int) $code : 'unknown'));
        }
        throw new UnexpectedValueException('Ошибка ответа GraphQL', is_numeric($code ?? null) ? (int) $code : 0);
    }
    return $result['data'];
}

function sparkRows(bool $ccs2): array
{
    $query = $ccs2
        ? 'query ChargingStationsList($page: Page, $connectors: ConnectorType) { ChargingStationsList(page: $page, connectors: $connectors) { count rows { id } } }'
        : 'query ChargingStationsList($page: Page) { ChargingStationsList(page: $page) { count rows { id seqNo name active address blacklisted forceBlocked coordinates { latitude longitude } evses { id connectors { id type status pending chargingFinished activeTransactionBrief { percentage } } } } } }';
    $rows = [];
    $total = null;
    $deadline = microtime(true) + 22;
    for ($page = 1; $page <= 100 && microtime(true) < $deadline; $page++) {
        $variables = ['page' => ['size' => 100, 'number' => $page]];
        if ($ccs2) {
            $variables['connectors'] = ['type' => ['in' => ['C_CCS2']]];
        }
        $data = graphql('https://api.itcharge.ru/graphql/v1', $query, $variables, [
            'tenant: spark', 'x-application-version: 2.3.3-ios',
        ])['ChargingStationsList'] ?? [];
        if (!is_int($data['count'] ?? null) || !is_array($data['rows'] ?? null)
            || ($total !== null && $total !== $data['count'])) {
            break;
        }
        $total = $data['count'];
        foreach ($data['rows'] as $row) {
            $rows[(string) $row['id']] = $row;
        }
        if (count($rows) === $total) {
            return $rows;
        }
        if (!$data['rows'] || count($rows) > $total) {
            break;
        }
    }
    throw new RuntimeException('Получен неполный список SPARK KG');
}

function sparkStations(array $rows, array $ccs2 = []): array
{
    $stations = [];
    foreach ($rows as $row) {
        $lat = $row['coordinates']['latitude'] ?? null;
        $lng = $row['coordinates']['longitude'] ?? null;
        if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            continue;
        }
        $id = $row['id'];
        $active = !empty($row['active']);
        $blocked = !empty($row['forceBlocked']) || !empty($row['blacklisted']);
        $connectors = [];
        foreach ($row['evses'] ?? [] as $device) {
            foreach ($device['connectors'] ?? [] as $connector) {
                $status = $connector['status'] ?: 'UNKNOWN';
                $pending = !empty($connector['pending']);
                $connectors[] = [
                    'id' => "$id:{$device['id']}:{$connector['id']}",
                    'evseId' => $device['id'], 'connectorId' => $connector['id'],
                    'type' => $connector['type'] ?? null, 'status' => $status, 'pending' => $pending,
                    'chargingFinished' => !empty($connector['chargingFinished']),
                    'percentage' => $connector['activeTransactionBrief']['percentage'] ?? null,
                    'tariff' => $connector['tariff'] ?? null,
                    'powerKw' => $connector['power'] ?? null,
                    'available' => $active && !$blocked && $status === 'AVAILABLE' && !$pending,
                ];
            }
        }
        $stations[] = stationWithConnectors([
            'id' => "spark:$id", 'sourceId' => $id, 'seqNo' => $row['seqNo'] ?? null, 'operator' => 'SPARK KG',
            'name' => $row['name'], 'address' => $row['address'] ?? '',
            'lat' => (float) $lat, 'lng' => (float) $lng, 'active' => $active, 'blocked' => $blocked,
            'supportedConnectorTypes' => isset($ccs2[(string) $id]) ? ['CCS2'] : ($row['supportedConnectorTypes'] ?? []),
            'powerKw' => null,
        ], $connectors);
    }
    return $stations;
}

function charge24Headers(): array
{
    // Only an operator-issued server credential for this exact GraphQL endpoint.
    $authorization = trim((string) (getenv('CHARGE24_AUTHORIZATION') ?: (ev_config()['CHARGE24_AUTHORIZATION'] ?? '')));
    if ($authorization === '') {
        $token = getenv('CHARGE24_API_TOKEN');
        if ($token === false || $token === '') {
            return [];
        }
        if (!preg_match('/\\A[A-Za-z0-9._~+\\/-]+=*\\z/', $token)) {
            throw new RuntimeException('Некорректный формат токена Charge24');
        }
        return ['Authorization: Bearer ' . $token];
    }
    if (preg_match('/[[:cntrl:]]/', $authorization)) {
        throw new RuntimeException('Invalid Charge24 configuration');
    }
    return ['Authorization: ' . $authorization];
}

function chargeStations(?callable $request = null): array
{
    $request ??= 'graphql';
    $headers = charge24Headers();
    $query = <<<'GRAPHQL'
query PullPoint($checkpoint: PointInputCheckpoint!, $limit: Int!) {
  pullPoint(checkpoint: $checkpoint, limit: $limit) {
    documents { id name status isOpen lat lng deleted
      locationGroup { id name address data { latitude longitude } }
      data { latitude longitude address tariffPower tariffPrice }
      connectors { connectorId status data { name percentage } }
    }
    checkpoint { id updatedAt }
  }
}
GRAPHQL;
    $cursor = ['id' => '0', 'updatedAt' => 0];
    $seen = [];
    $stations = [];
    $deadline = microtime(true) + 32;
    for ($page = 0; $page < 200 && microtime(true) < $deadline; $page++) {
        $data = $request('https://charge24.app/graphql', $query, ['checkpoint' => $cursor, 'limit' => 25], $headers)['pullPoint'] ?? [];
        $rows = $data['documents'] ?? null;
        if (!is_array($rows)) {
            break;
        }
        foreach ($rows as $row) {
            if (($row['deleted'] ?? false) === true) {
                unset($stations[$row['id']]);
                continue;
            }
            $lat = $row['lat'] ?? $row['data']['latitude'] ?? $row['locationGroup']['data']['latitude'] ?? null;
            $lng = $row['lng'] ?? $row['data']['longitude'] ?? $row['locationGroup']['data']['longitude'] ?? null;
            if (!is_numeric($lat) || !is_numeric($lng) || $lat < 39 || $lat > 44 || $lng < 69 || $lng > 81) {
                continue;
            }
            // Charge24 may retain Available on every port while the point is offline.
            $active = ($row['isOpen'] ?? true) !== false
                && strtolower(trim((string) ($row['status'] ?? ''))) !== 'off';
            $connectors = [];
            foreach ($row['connectors'] ?? [] as $connector) {
                $status = $active ? ($connector['status'] ?? 'UNKNOWN') : 'Unavailable';
                $connectors[] = [
                    'id' => (string) ($connector['connectorId'] ?? ''),
                    'type' => $connector['data']['name'] ?? null, 'status' => $status,
                    'percentage' => $active ? ($connector['data']['percentage'] ?? null) : null,
                    'available' => in_array(strtolower($status), ['available', 'free'], true),
                ];
            }
            $stations[$row['id']] = stationWithConnectors([
                'id' => 'charge24:' . $row['id'], 'operator' => 'Charge24',
                'name' => $row['name'] ?: 'Зарядная станция',
                'address' => $row['data']['address'] ?? $row['locationGroup']['address'] ?? '',
                'lat' => (float) $lat, 'lng' => (float) $lng, 'active' => $active,
                'blocked' => false, 'powerKw' => $row['data']['tariffPower'] ?? null,
                'price' => $row['data']['tariffPrice'] ?? null,
            ], $connectors);
        }
        $next = $data['checkpoint'] ?? null;
        if (count($rows) < 25) {
            if ($stations) {
                return array_values($stations);
            }
            break;
        }
        if (!isset($next['id']) || (string) $next['id'] === '' || !is_numeric($next['updatedAt'] ?? null)) {
            break;
        }
        $cursor = ['id' => (string) $next['id'], 'updatedAt' => (float) $next['updatedAt']];
        $key = json_encode($cursor);
        if (isset($seen[$key])) {
            break;
        }
        $seen[$key] = true;
    }
    throw new RuntimeException('Получен неполный список Charge24');
}

function evionActivePercentages(): array
{
    $curl = curl_init('https://electrifly.ru/api/transaction/active/list');
    curl_setopt_array($curl, [
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json, text/plain, */*',
            'protocol: kg.evion.app|1.10.1|211|ios|27.3',
            'User-Agent: kg.evion.app',
            'Accept-Language: ru',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 12,
    ]);
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($body === false || $status !== 200) {
        throw new RuntimeException("EVION sessions HTTP $status");
    }
    $sessions = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($sessions) || !array_is_list($sessions)) {
        throw new RuntimeException('EVION: некорректные данные активных сессий');
    }
    $percentages = [];
    foreach ($sessions as $session) {
        if (!is_array($session) || ($session['completed'] ?? null) !== false) {
            continue;
        }
        $connectorId = $session['connector']['_id'] ?? null;
        $locationId = $session['location']['_id'] ?? null;
        $soc = $session['soc'] ?? $session['socEnd'] ?? null;
        if (!is_string($connectorId) || $connectorId === '' || !is_string($locationId) || $locationId === ''
            || !is_numeric($soc) || (float) $soc < 0 || (float) $soc > 100) {
            continue;
        }
        $key = $locationId . ':' . $connectorId;
        $startedAt = is_numeric($session['startTime'] ?? null) ? (float) $session['startTime'] : 0;
        if (!isset($percentages[$key]) || $startedAt > $percentages[$key]['start']) {
            $percentages[$key] = ['start' => $startedAt, 'percent' => (float) $soc];
        }
    }
    return $percentages;
}

function evionStations(): array
{
    $curl = curl_init('https://electrifly.ru/api/location/list');
    curl_setopt_array($curl, [
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json, text/plain, */*',
            'protocol: kg.evion.app|1.10.1|211|ios|27.3',
            'User-Agent: kg.evion.app',
            'Accept-Language: ru',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 15,
    ]);
    $body = curl_exec($curl);
    $httpStatus = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($body === false || $httpStatus !== 200) {
        throw new RuntimeException("EVION HTTP $httpStatus");
    }
    $rows = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($rows) || !array_is_list($rows)) {
        throw new RuntimeException('EVION: некорректный список локаций');
    }
    if (!$rows) {
        throw new RuntimeException('EVION: пустой каталог');
    }
    // Session endpoint may be unavailable independently; station statuses still load.
    try {
        $activePercentages = evionActivePercentages();
    } catch (Throwable $error) {
        $activePercentages = [];
    }
    $stations = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $lat = $row['coordinates']['latitude'] ?? null;
        $lng = $row['coordinates']['longitude'] ?? null;
        if (!is_numeric($lat) || !is_numeric($lng) || $lat < 39 || $lat > 44 || $lng < 69 || $lng > 81) {
            continue;
        }
        $connectors = [];
        foreach ($row['evses'] ?? [] as $evse) {
            foreach ($evse['connectors'] ?? [] as $connector) {
                $status = strtoupper((string) ($connector['status'] ?? 'UNKNOWN'));
                $ocppStatus = strtoupper((string) ($connector['ocppStatus'] ?? ''));
                $emergency = !empty($evse['emergency']);
                $available = $status === 'AVAILABLE' && $ocppStatus === 'AVAILABLE' && !$emergency;
                $tariffs = array_values(array_filter(array_map(
                    static fn ($tariff) => is_array($tariff) ? ($tariff['text'] ?? null) : null,
                    $connector['tariffs'] ?? []
                )));
                $connectors[] = [
                    'id' => (string) ($connector['_id'] ?? ''),
                    'connectorId' => $connector['_id'] ?? null,
                    'evseId' => $evse['_id'] ?? null,
                    'type' => $connector['standard'] ?? null,
                    'status' => $emergency ? 'UNAVAILABLE' : ($ocppStatus === 'FINISHING' ? 'FINISHING' : ($ocppStatus === 'PREPARING' ? 'PREPARING' : $status)),
                    'ocppStatus' => $connector['ocppStatus'] ?? null,
                    'percentage' => in_array($status, ['CHARGING', 'OCCUPIED'], true) && !$emergency
                        && isset($activePercentages[(string) ($row['_id'] ?? '') . ':' . (string) ($connector['_id'] ?? '')])
                        ? $activePercentages[(string) ($row['_id'] ?? '') . ':' . (string) ($connector['_id'] ?? '')]['percent'] : null,
                    'powerKw' => is_numeric($connector['power'] ?? null) ? (float) $connector['power'] : null,
                    'tariff' => $tariffs ? implode(', ', $tariffs) : null,
                    'available' => $available,
                ];
            }
        }
        if (!$connectors) {
            continue;
        }
        $powers = array_column($connectors, 'powerKw');
        $stations[] = stationWithConnectors([
            'id' => 'evion:' . (string) ($row['_id'] ?? ''),
            'sourceId' => (string) ($row['_id'] ?? ''),
            'operator' => 'EVION',
            'name' => $row['name'] ?? 'EVION',
            'address' => $row['address'] ?? '',
            'lat' => (float) $lat, 'lng' => (float) $lng,
            'active' => true, 'blocked' => false,
            'powerKw' => $powers ? (max($powers) ?: null) : null,
        ], $connectors);
    }
    if (!$stations) {
        throw new RuntimeException('EVION: нет станций с корректными координатами и разъёмами');
    }
    return $stations;
}

function wewayStations(): array
{
    $curl = curl_init('https://users.weway.tech/api/v1/stations/?page=1&size=100');
    curl_setopt_array($curl, [
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 12,
    ]);
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($body === false || $status !== 200) {
        throw new RuntimeException("WeWay HTTP $status");
    }
    $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    $rows = $payload['items'] ?? null;
    if (!is_array($rows) || !is_int($payload['total'] ?? null)
        || count($rows) !== $payload['total'] || ($payload['pages'] ?? null) !== 1) {
        throw new RuntimeException('WeWay: неполный каталог');
    }
    $stations = [];
    foreach ($rows as $row) {
        $lat = $row['latitude'] ?? null;
        $lng = $row['longitude'] ?? null;
        if (!is_numeric($lat) || !is_numeric($lng) || $lat < 39 || $lat > 44 || $lng < 69 || $lng > 81) {
            continue;
        }
        $active = ($row['online'] ?? false) === true && ($row['state'] ?? null) === 1;
        $connectors = [];
        foreach ($row['connectors'] ?? [] as $group) {
            foreach ($group['items'] ?? [] as $connector) {
                $portStatus = strtoupper((string) ($connector['status'] ?? 'UNKNOWN'));
                $connectors[] = [
                    'id' => (string) ($connector['ocpp_16_id'] ?? ''),
                    'connectorId' => $connector['ocpp_16_id'] ?? null,
                    'type' => $group['connector_type'] ?? null,
                    'status' => $portStatus, 'percentage' => null,
                    'powerKw' => is_numeric($connector['power'] ?? null) ? (float) $connector['power'] : null,
                    'position' => $connector['position'] ?? null,
                    'available' => $active && $portStatus === 'AVAILABLE',
                ];
            }
        }
        $promotions = $row['promotions'] ?? [];
        $restricted = false;
        foreach ($promotions as $promotion) {
            if (preg_match('/только для сотрудников|ограничен.*доступ/ui', (string) $promotion)) {
                $restricted = true;
                break;
            }
        }
        $powers = array_column($connectors, 'powerKw');
        $stations[] = stationWithConnectors([
            'id' => 'weway:' . (string) ($row['identity'] ?? $row['id']),
            'sourceId' => (string) ($row['identity'] ?? ''),
            'operator' => 'WeWay', 'name' => $row['name'] ?? 'Зарядная станция',
            'address' => $row['address'] ?? '', 'lat' => (float) $lat, 'lng' => (float) $lng,
            'active' => $active, 'blocked' => !$active, 'restricted' => $restricted,
            'promotions' => $promotions,
            'powerKw' => $powers ? (max($powers) ?: null) : null,
        ], $connectors);
    }
    return $stations;
}

function tazatokStations(): array
{
    $curl = curl_init('https://api.ecoauto.kg/api/v1/stations');
    curl_setopt_array($curl, [
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 6,
    ]);
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($body === false || $status !== 200) {
        throw new RuntimeException("TazaTok HTTP $status");
    }
    return normalizeTazatok(json_decode($body, true, 512, JSON_THROW_ON_ERROR));
}

function normalizeTazatok(array $data): array
{
    $rows = $data['items'] ?? null;
    if (!is_array($rows) || !$rows || count($rows) !== ($data['total'] ?? null)) {
        throw new RuntimeException('Получен неполный список TazaTok');
    }

    $stations = [];
    foreach ($rows as $row) {
        $id = (string) ($row['id'] ?? '');
        $lat = $row['lat'] ?? null;
        $lng = $row['lng'] ?? null;
        if ($id === '' || !is_numeric($lat) || !is_numeric($lng) || $lat < 39 || $lat > 44 || $lng < 69 || $lng > 81) {
            continue;
        }

        $online = ($row['online'] ?? null) === true;
        $price = $row['price_per_kwh'] ?? null;
        $tariff = is_numeric($price) && $price >= 0
            ? ['type' => 'PER_E', 'currency' => 'KGS', 'amount' => (float) $price] : null;
        $power = $row['max_power_kw'] ?? null;
        $name = $row['name'] ?? 'TazaTok';
        $connectors = [];
        foreach ($row['connectors'] ?? [] as $port) {
            $number = $port['connector_id'] ?? null;
            if ($number === null) {
                continue;
            }
            $status = match (strtoupper((string) ($port['status'] ?? ''))) {
                'AVAILABLE' => 'AVAILABLE',
                'BUSY', 'CHARGING', 'OCCUPIED' => 'OCCUPIED',
                'FAULTED', 'UNAVAILABLE', 'FINISHING', 'PREPARING', 'RESERVED' => strtoupper($port['status']),
                default => 'UNKNOWN',
            };
            $type = $port['connector_type'] ?? null;
            if ($type === 'GB/T' && preg_match('/\b(AC|DC)\s*\d/i', $name, $current)) {
                $type = 'GBT_' . strtoupper($current[1]);
            }
            $percentage = $port['soc_current'] ?? null;
            $connectors[] = [
                'id' => "$id:$number", 'connectorId' => $number,
                'type' => $type, 'status' => $online ? $status : 'UNAVAILABLE',
                'available' => $online && $status === 'AVAILABLE',
                'percentage' => $online && $status === 'OCCUPIED' && is_numeric($percentage)
                    && $percentage >= 0 && $percentage <= 100 ? (float) $percentage : null,
                'tariff' => $tariff,
            ];
        }
        $stations[] = stationWithConnectors([
            'id' => "tazatok:$id", 'sourceId' => $id, 'seqNo' => $row['station_number'] ?? null,
            'operator' => 'TazaTok', 'name' => $name,
            'address' => ($row['address'] ?? '') ?: ($row['city'] ?? ''),
            'lat' => (float) $lat, 'lng' => (float) $lng, 'active' => $online, 'blocked' => false,
            'powerKw' => is_numeric($power) && $power > 0 ? (float) $power : null,
        ], $connectors);
    }
    if (!$stations) {
        throw new RuntimeException('TazaTok: нет станций с корректными координатами');
    }
    return $stations;
}

function stationWithConnectors(array $station, array $connectors): array
{
    return $station + [
        'connectors' => $connectors,
        'availableConnectors' => count(array_filter($connectors, static fn ($c) => $c['available'])),
        'totalConnectors' => count($connectors),
    ];
}

function groupSites(array $stations): array
{
    $groups = [];
    foreach ($stations as $station) {
        $key = stationSiteId($station);
        $groups[$key] ??= [
            'id' => $key, 'operator' => $station['operator'],
            'name' => $station['siteName'] ?? preg_replace('/\s+№\d+\b.*$/u', '', $station['name']),
            'address' => $station['address'], 'lat' => $station['lat'], 'lng' => $station['lng'],
            'devices' => [], 'supportedConnectorTypes' => [], 'availableConnectors' => 0, 'totalConnectors' => 0,
        ];
        $groups[$key]['devices'][] = $station;
        $groups[$key]['supportedConnectorTypes'] = array_values(array_unique(array_merge(
            $groups[$key]['supportedConnectorTypes'], $station['supportedConnectorTypes']
        )));
        $groups[$key]['availableConnectors'] += $station['availableConnectors'];
        $groups[$key]['totalConnectors'] += $station['totalConnectors'];
        if (isset($station['occupiedConnectors'])) {
            $groups[$key]['occupiedConnectors'] = ($groups[$key]['occupiedConnectors'] ?? 0) + $station['occupiedConnectors'];
        }
    }
    return array_values($groups);
}

function isFresh(?array $data, int $ttl): bool
{
    return $data !== null && time() - $data['checkedAt'] < (!empty($data['error']) ? ($data['retryDelay'] ?? 30) : $ttl);
}

function loadCached(string $key, callable $loader, ?callable $fallback = null, int $ttl = 300): array
{
    $path = cachePath($key);
    $cached = readCache($path);
    if (isFresh($cached, $ttl)) {
        return $cached;
    }
    $lock = @fopen($path . '.lock', 'c');
    if ($lock !== false && !flock($lock, LOCK_EX | ($cached !== null ? LOCK_NB : 0))) {
        fclose($lock);
        if ($cached !== null) {
            return $cached;
        }
        $lock = false;
    }
    if ($key === 'redpay' && $lock === false) {
        return ['stations'=>[], 'source'=>'none', 'error'=>'Кэш недоступен', 'updatedAt'=>null];
    }
    try {
        $cached = readCache($path) ?? $cached;
        if (isFresh($cached, $ttl)) {
            return $cached;
        }
        try {
            $result = $loader() + ['source' => 'live', 'updatedAt' => gmdate(DATE_ATOM), 'error' => null];
        } catch (Throwable $error) {
            $stations = $cached === null && $fallback !== null ? $fallback() : [];
            $result = $cached ?? ['stations' => $stations, 'source' => $stations ? 'snapshot' : 'none', 'updatedAt' => null];
            $result['error'] = $error instanceof RedPayException ? $error->getMessage() : 'Данные временно недоступны';
            if ($key === 'charge24' && $error->getCode() === 517) $result['retryDelay'] = 300;
            elseif ($key === 'charge24') unset($result['retryDelay']);
            if ($error instanceof RedPayException) $result['retryDelay'] = $error->retryDelay;
        }
        $result['checkedAt'] = time();
        $temp = @tempnam(dirname($path), 'tesla-map-');
        if ($temp !== false) {
            try {
                if (@file_put_contents($temp, json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE))) {
                    @rename($temp, $path);
                }
            } finally {
                if (is_file($temp)) {
                    @unlink($temp);
                }
            }
        }
        return $result;
    } finally {
        if ($lock !== false) {
            fclose($lock);
        }
    }
}

function sparkSnapshot(): array
{
    $snapshot = json_decode((string) @file_get_contents(__DIR__ . '/spark-snapshot.json'), true);
    return sparkStations($snapshot['rows'] ?? []);
}

function sparkCardDetails(string $stationId): array
{
    $query = <<<'GRAPHQL'
query ChargingStationCard($id: String) {
  ChargingStationCard(id: $id) {
    id
    evses {
      id
      connectors {
        id evseId type status chargingFinished power
        activeTransactionBrief { percentage estimatedChargingTime }
        tariff { type amount currency }
      }
    }
  }
}
GRAPHQL;
    $headers = ['tenant: spark', 'x-application-version: 2.3.3-ios'];
    // Optional server-side credential, never expose it in frontend JavaScript.
    $token = trim((string) getenv('SPARK_API_TOKEN'));
    if ($token === '') {
        // Dedicated private credential file (outside the site's public directory).
        $privateFile = '/home/g143326/.spark-api-token';
        if (is_file($privateFile) && is_readable($privateFile)) {
            $token = trim((string) file_get_contents($privateFile));
        }
    }
    if ($token !== '') {
        $headers[] = 'Authorization: ' . $token;
    }
    $card = graphql('https://api.itcharge.ru/graphql/v1', $query, ['id' => $stationId], $headers)['ChargingStationCard'] ?? [];
    $connectors = [];
    foreach ($card['evses'] ?? [] as $device) {
        foreach ($device['connectors'] ?? [] as $connector) {
            $percentage = $connector['activeTransactionBrief']['percentage'] ?? null;
            $occupied = ($connector['status'] ?? '') === 'OCCUPIED' && empty($connector['chargingFinished']);
            $percent = $occupied && is_numeric($percentage) && (float) $percentage >= 0 && (float) $percentage <= 100
                ? (float) $percentage : null;
            $tariff = $connector['tariff'] ?? null;
            $amount = is_array($tariff) && is_numeric($tariff['amount'] ?? null) ? (float) $tariff['amount'] : null;
            $connectors[$device['id'] . ':' . $connector['id']] = [
                'percentage' => $percent,
                'tariff' => $amount === null ? null : [
                    'amount' => $amount,
                    'currency' => $tariff['currency'] ?? 'KGS',
                    'type' => $tariff['type'] ?? null,
                ],
                'powerKw' => is_numeric($connector['power'] ?? null) ? (float) $connector['power'] : null,
            ];
        }
    }
    return $connectors;
}

function loadStationProvider(string $network, int $ttl = 300): array
{
    if ($network === 'redpay') {
        $token = redpay_token();
        if (!redpay_enabled() || $token === '') {
            return ['stations'=>[], 'source'=>'disabled', 'updatedAt'=>null, 'error'=>null];
        }
        return loadCached('redpay', static fn (): array => redpay_stations($token), null, REDPAY_MIN_INTERVAL);
    }
    if ($network === 'spark') {
        return loadCached('spark-v4', static function (): array {
            $rows = sparkRows(false);
            try {
                return ['stations' => sparkStations($rows, sparkRows(true)), 'connectorTypesError' => null];
            } catch (Throwable $error) {
                return ['stations' => sparkStations($rows), 'connectorTypesError' => 'Данные временно недоступны'];
            }
        }, 'sparkSnapshot', $ttl);
    }
    $loader = match ($network) {
        'charge24' => 'chargeStations',
        'weway' => 'wewayStations',
        'evion' => 'evionStations',
        'tazatok' => 'tazatokStations',
    };
    return loadCached($network, static fn (): array => ['stations' => $loader()], null, $ttl);
}

function clearStationAvailability(array $stations): array
{
    foreach ($stations as &$station) {
        foreach ($station['connectors'] as &$port) {
            $port['status'] = $port['ocppStatus'] = 'UNKNOWN';
            $port['available'] = $port['pending'] = $port['chargingFinished'] = false;
            $port['percentage'] = null;
        }
        unset($port);
        $station['availableConnectors'] = $station['occupiedConnectors'] = 0;
    }
    unset($station);
    return $stations;
}

function readMapStationProvider(string $network): array
{
    $empty = ['stations' => [], 'source' => 'none', 'updatedAt' => null, 'error' => null];
    if ($network === 'redpay' && (!redpay_enabled() || redpay_token() === '')) {
        return array_replace($empty, ['source' => 'disabled']);
    }
    $cached = (readCache(cachePath($network === 'spark' ? 'spark-v4' : $network)) ?? []) + $empty;
    if ($network === 'spark' && !$cached['stations']) {
        $cached['stations'] = sparkSnapshot();
        if ($cached['stations']) $cached['source'] = 'snapshot';
    }
    return stationAvailabilitySnapshot($network, $cached);
}

function stationAvailabilitySnapshot(string $network, array $cached): array
{
    // Cron checks once per minute. Keep locations visible when live status expires.
    $maxAge = $network === 'redpay' ? REDPAY_MAX_AGE : 360;
    $observed = strtotime($cached['updatedAt'] ?? '') ?: 0;
    if ($cached['stations'] && ($cached['error'] || time() - $observed > $maxAge)) {
        if ($network === 'charge24') $cached['error'] = 'Данные временно недоступны';
        $cached['stations'] = clearStationAvailability($cached['stations']);
        if ($cached['source'] === 'live') $cached['source'] = 'cache';
    }
    return $cached;
}

// The background worker uses the same normalization as the public API.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__ && defined('EV_STATIONS_LIBRARY')) return;
if (PHP_SAPI === 'cli') {
    if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;
    if (($argv[1] ?? '') === '--check-charge24') {
        // Bypass the cache in both directions, including on partial failures.
        try {
            $points = chargeStations();
            $ports = $known = 0;
            foreach ($points as $point) {
                foreach ($point['connectors'] as $port) {
                    $ports++;
                    if (!in_array(strtoupper(trim($port['status'])), ['', 'UNKNOWN'], true)) $known++;
                }
            }
            printf("Charge24 stations=%d connectors=%d known=%d\n", count($points), $ports, $known);
            exit($known ? 0 : 1);
        } catch (Throwable $error) {
            fwrite(STDERR, $error->getCode() === 517 ? "Charge24 GraphQL 517\n" : "Charge24 check failed\n");
            exit(1);
        }
    }
    if (($argv[1] ?? '') === '--refresh-provider') {
        $network = $argv[2] ?? '';
        if (!in_array($network, ['spark', 'charge24', 'weway', 'evion', 'tazatok', 'redpay'], true)) exit(2);
        loadStationProvider($network);
        exit;
    }
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (isset($_GET['sparkCard'])) {
    $stationId = is_string($_GET['sparkCard']) ? strtolower($_GET['sparkCard']) : '';
    if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $stationId)) {
        http_response_code(400);
        echo '{"error":"Invalid station ID"}';
        exit;
    }
    $sparkCatalog = readCache(cachePath('spark-v4'));
    $knownIds = array_column($sparkCatalog['stations'] ?? [], 'sourceId');
    if (!in_array($stationId, $knownIds, true)
        && !in_array($stationId, array_column(sparkSnapshot(), 'sourceId'), true)) {
        http_response_code(404);
        echo '{"error":"Station not found"}';
        exit;
    }
    $card = loadCached("spark-card-$stationId", static function () use ($stationId): array {
        return ['connectors' => sparkCardDetails($stationId)];
    }, null, 45);
    if (!empty($card['error'])) {
        http_response_code(502);
        echo '{"error":"SPARK card unavailable"}';
    } else {
        echo json_encode(['connectors' => (object) $card['connectors']], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

$mapView = ($_GET['view'] ?? null) === 'map';
$cacheOnlyMap = $mapView && stationSharedCacheDirectory() !== null;
$catalogStarted = hrtime(true);
$providerLoader = $cacheOnlyMap ? 'readMapStationProvider' : 'loadStationProvider';
$spark = $providerLoader('spark');
$charge = $providerLoader('charge24');
if (!$cacheOnlyMap) $charge = stationAvailabilitySnapshot('charge24', $charge);
$charge = charge24ReadStream($charge);
$weway = $providerLoader('weway');
$evion = $providerLoader('evion');
$tazatok = $providerLoader('tazatok');
$tazatok['count'] = count($tazatok['stations']);
$redpay = $providerLoader('redpay');
$redpayStations = $redpay['stations'];
$redpay['count'] = count($redpayStations);
if (!$cacheOnlyMap && (!empty($redpay['error']) || time() - (strtotime($redpay['updatedAt'] ?? '') ?: 0) > REDPAY_MAX_AGE)) {
    $redpayStations = clearStationAvailability($redpayStations);
}
unset($redpay['stations'], $redpay['checkedAt'], $redpay['retryDelay']);
if ($redpay['error']) $redpay['error'] = 'Данные временно недоступны';
$spark['count'] = count($spark['stations']);
$charge['count'] = count($charge['stations']);
$weway['count'] = count($weway['stations']);
$evion['count'] = count($evion['stations']);
$stations = array_merge(
    $mapView ? [] : $spark['stations'],
    $charge['stations'], $weway['stations'], $evion['stations'], $tazatok['stations'],
    $mapView ? [] : $redpayStations
);
$sites = array_merge(groupSites($spark['stations']), groupSites($redpayStations));
if ($mapView && !$stations && !$sites) http_response_code(503);
unset($spark['stations'], $spark['checkedAt'], $charge['stations'], $charge['checkedAt'], $weway['stations'], $weway['checkedAt'], $evion['stations'], $evion['checkedAt'], $tazatok['stations'], $tazatok['checkedAt']);
// Old cache entries may still contain upstream diagnostics.
foreach ([&$spark, &$charge, &$weway, &$evion, &$tazatok] as &$provider) {
    unset($provider['retryDelay']);
    if (!empty($provider['error'])) {
        $provider['error'] = 'Данные временно недоступны';
    }
}
unset($provider);
if (!empty($charge['error'])) $charge['error'] = 'Статусы временно недоступны. Проверьте разъём в Charge24.';
if (!empty($spark['connectorTypesError'])) {
    $spark['connectorTypesError'] = 'Данные временно недоступны';
}
$catalog = json_encode([
    'stations' => $stations, 'sites' => $sites, 'meta' => ['spark' => $spark, 'charge24' => $charge, 'weway' => $weway, 'evion' => $evion, 'tazatok' => $tazatok, 'redpay' => $redpay],
], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
if ($cacheOnlyMap) {
    header('Server-Timing: station-cache;dur=' . (int) ((hrtime(true) - $catalogStarted) / 1e6));
}
echo $catalog;
