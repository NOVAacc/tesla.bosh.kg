<?php
declare(strict_types=1);
ini_set('display_errors', '0');
require_once __DIR__ . '/station-cache.php';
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

function sparkRows(bool $ccs2, ?callable $request = null): array
{
    $request ??= 'graphql';
    $retried = false;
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
        $headers = ['tenant: spark', 'x-application-version: 2.3.3-ios'];
        try {
            $data = $request('https://api.itcharge.ru/graphql/v1', $query, $variables, $headers)['ChargingStationsList'] ?? [];
        } catch (RuntimeException | JsonException $error) {
            $code = $error->getCode();
            $transient = $error instanceof JsonException || $code === 0 || $code === 408 || ($code >= 500 && $code <= 599);
            if ($retried || !$transient || microtime(true) + 8.5 >= $deadline) throw $error;
            $retried = true;
            error_log('SPARK catalog page retry: page=' . $page . ' code=' . $code);
            usleep(400000);
            $data = $request('https://api.itcharge.ru/graphql/v1', $query, $variables, $headers)['ChargingStationsList'] ?? [];
        }
        if (!is_int($data['count'] ?? null) || !is_array($data['rows'] ?? null)
            || ($total !== null && $total !== $data['count'])) {
            break;
        }
        $total = $data['count'];
        if (!$ccs2 && $total === 0) throw new RuntimeException('SPARK catalog unexpectedly empty');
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

// Public map reads only the local v2 snapshot. No upstream requests.
function charge24MapSnapshot(string $raw, int $now): array
{
    $empty = ['stations'=>[], 'source'=>'snapshot', 'updatedAt'=>null, 'error'=>'snapshot_unavailable'];
    $d = json_decode($raw, true);
    $rows = $d['stations'] ?? null;
    $stamp = is_string($d['received_at'] ?? null) ? strtotime($d['received_at']) : false;
    if (!$stamp || ($d['schema_version'] ?? null) !== 2 || !is_array($rows)
        || !$rows || count($rows) !== ($d['stations_in_response'] ?? null)) return $empty;
    $fresh = $now - $stamp <= 900 && $now - $stamp >= -60;
    $stations = [];
    $str = static fn($v) => is_scalar($v) ? trim((string)$v) : '';
    foreach ($rows as $s) {
        if (!is_array($s)) continue;
        $key = $str($s['id'] ?? $s['number'] ?? null);
        if ($key === '') continue;
        $id = 'charge24:'.rawurlencode($key);
        $data = $s['data'] ?? [];
        $group = $s['locationGroup'] ?? [];
        $coords = $group['data'] ?? [];
        foreach ([[$s['lat']??null,$s['lng']??null],[$data['latitude']??null,$data['longitude']??null],
            [$coords['latitude']??null,$coords['longitude']??null]] as [$lat,$lng]) {
            if (is_numeric($lat) && is_numeric($lng) && $lat >= 39 && $lat <= 44 && $lng >= 69 && $lng <= 81) break;
            $lat = null;
        }
        if ($lat === null) continue;
        $open = ($s['status']??null) === 'active' && ($s['isOpen']??true) !== false;
        $ports = [];
        foreach (is_array($s['connectors']??null) ? $s['connectors'] : [] as $i=>$p) {
            if (!is_array($p)) continue;
            $num = $str($p['connectorId']??null);
            $pid = $id.':port:'.($num === '' ? 'missing:'.$i : rawurlencode($num));
            $status = $fresh && $open && !isset($ports[$pid]) ? match ($p['status']??null) {
                'Charging'=>'CHARGING', 'Available'=>'AVAILABLE', 'Preparing'=>'PREPARING',
                'Faulted'=>'FAULTED', 'Unavailable'=>'UNAVAILABLE', default=>'UNKNOWN',
            } : 'UNKNOWN';
            $pct = $p['data']['percentage']??null;
            $type = strtoupper($str($p['data']['name']??null));
            $ports[$pid] = [
                'tariff'=>$str($data['tariffPrice']??null), 'id'=>$pid, 'connectorId'=>$num, 'status'=>$status, 'available'=>$status==='AVAILABLE',
                'type'=>match ($type) {'GBT','GB/T'=>'GB/T','CCS 2'=>'CCS2',default=>$type ?: null},
                'percentage'=>$status==='CHARGING' && (is_float($pct)||is_int($pct)) && $pct>=0 && $pct<=100 ? $pct : null,
            ];
        }
        $number = $str($s['number']??null);
        $power = $data['tariffPower']??null;
        $stations[$id] = stationWithConnectors([
            'id'=>$id, 'sourceId'=>$key, 'seqNo'=>$number, 'operator'=>'Charge24',
            'name'=>$str($s['name']??null) ?: ($str($data['name']??null) ?: 'Charge24 №'.($number ?: $key)),
            'address'=>$str($data['address']??null) ?: $str($group['address']??null),
            'lat'=>(float)$lat, 'lng'=>(float)$lng, 'active'=>$open, 'blocked'=>false,
            'powerKw'=>is_numeric($power) && $power>0 ? (float)$power : null,
            'supportedConnectorTypes'=>array_values(array_unique(array_filter(array_column($ports,'type')))),
            'occupiedConnectors'=>count(array_filter($ports, static fn($p)=>$p['status']==='CHARGING')),
        ], array_values($ports));
    }
    return ['stations'=>array_values($stations), 'source'=>'snapshot', 'updatedAt'=>gmdate('c',$stamp),
        'error'=>$fresh && $stations ? null : 'snapshot_unavailable'];
}

// Legacy upstream provider stays disabled.
function chargeStations(?callable $request = null): array
{
    return [];
}

// EVION catalog IDs and transaction IDs may be from different namespaces.
function evionSocText($value): string
{
    if (!is_string($value) && !is_int($value)) return '';
    $value = trim((string) $value);
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function evionSocMatchKey(array $location, $reference, $standard): ?string
{
    $parts = [
        evionSocText($location['name'] ?? null),
        evionSocText($location['address'] ?? null),
        evionSocText($reference),
        evionSocText($standard),
    ];
    return in_array('', $parts, true) ? null : json_encode($parts, JSON_THROW_ON_ERROR);
}

// Only dual GB/T blocks with stable catalog order and live numbering evidence.
function evionDualGroups(array $rows): array
{
    $groups = [];
    foreach ($rows as $location) {
        foreach ($location['evses'] ?? [] as $evse) {
            $key = evionSocMatchKey($location, $evse['physicalReference'] ?? null, 'GBT_DC');
            if ($key === null) continue;
            $ports = $evse['connectors'] ?? [];
            if (count($ports) !== 1) {
                $groups[$key][] = null;
                continue;
            }
            $port = reset($ports);
            $lid = $location['_id'] ?? null;
            $pid = $port['_id'] ?? null;
            if (!is_string($lid) || $lid === '' || !is_string($pid) || $pid === ''
                || evionSocText($port['standard'] ?? null) !== 'gbt_dc') {
                $groups[$key][] = null;
                continue;
            }
            $groups[$key][] = [
                'id' => $lid . ':' . $pid,
                'state' => !empty($evse['emergency']) ? 'emergency' : evionSocText($port['ocppStatus'] ?? null),
            ];
        }
    }
    return array_filter($groups, static fn ($ports) => count($ports) === 2
        && !in_array(null, $ports, true) && $ports[0]['id'] !== $ports[1]['id']);
}

function evionSessionDualKey(array $session): ?string
{
    $location = $session['location'] ?? null;
    if (!is_array($location) || evionSocText($session['connector']['standard'] ?? null) !== 'gbt_dc') return null;
    $evseRef = evionSocText($session['evse']['physicalReference'] ?? null);
    $pointRef = evionSocText($session['chargePoint']['physicalReference'] ?? null);
    if ($evseRef !== '' && $pointRef !== '' && $evseRef !== $pointRef) return null;
    return evionSocMatchKey($location, $evseRef !== '' ? $evseRef : $pointRef, 'GBT_DC');
}

function evionSessionSequence(array $session): ?int
{
    $seq = $session['connector']['sequentialNumber'] ?? null;
    return in_array($seq, [1, 2, '1', '2'], true) ? (int) $seq : null;
}

function evionVerifiedDualGroups(array $rows, array $sessions, array $confirmation): array
{
    $first = evionDualGroups($rows);
    $second = evionDualGroups($confirmation);
    $active = [];
    foreach ($sessions as $session) {
        if (!is_array($session) || ($session['completed'] ?? null) !== false) continue;
        $key = evionSessionDualKey($session);
        if ($key !== null) $active[$key][] = $session;
    }
    $verified = [];
    $witnesses = 0;
    foreach ($first as $key => $ports) {
        $after = $second[$key] ?? [];
        if (array_column($ports, 'id') !== array_column($after, 'id')) continue;
        $charging = [];
        foreach ($ports as $i => $port) {
            if ($port['state'] === 'charging' && $after[$i]['state'] === 'charging') $charging[] = $i;
        }
        $ss = $active[$key] ?? [];
        if (count($ss) === 1 && count($charging) === 1) {
            $other = 1 - $charging[0];
            if ($ports[$other]['state'] === 'available' && $after[$other]['state'] === 'available') {
                if (evionSessionSequence($ss[0]) !== $charging[0] + 1) return [];
                $witnesses++;
            }
        }
        $seen = [];
        foreach ($ss as $session) {
            $seq = evionSessionSequence($session);
            if ($seq === null || isset($seen[$seq])) continue 2;
            $seen[$seq] = true;
        }
        foreach (array_keys($seen) as $seq) {
            if (!in_array($seq - 1, $charging, true)) continue 2;
        }
        foreach ($charging as $i) {
            if (isset($seen[$i + 1])) $verified[$key][$i + 1] = $ports[$i]['id'];
        }
    }
    return $witnesses > 0 ? $verified : [];
}

function evionMatchPercentages(array $rows, array $sessions, array $confirmation = []): array
{
    $dual = evionVerifiedDualGroups($rows, $sessions, $confirmation);
    $byId = $byPhysical = [];
    foreach ($rows as $location) {
        if (!is_array($location)) continue;
        $locationId = $location['_id'] ?? null;
        if (!is_string($locationId) || $locationId === '') continue;
        foreach ($location['evses'] ?? [] as $evse) {
            foreach ($evse['connectors'] ?? [] as $connector) {
                $connectorId = $connector['_id'] ?? null;
                if (!is_string($connectorId) || $connectorId === '') continue;
                $id = $locationId . ':' . $connectorId;
                $byId[$id][] = $id;
                $key = evionSocMatchKey($location, $evse['physicalReference'] ?? null, $connector['standard'] ?? null);
                if ($key !== null) $byPhysical[$key][] = $id;
            }
        }
    }
    $percentages = $seen = [];
    foreach ($sessions as $session) {
        if (!is_array($session) || ($session['completed'] ?? null) !== false) continue;
        $location = $session['location'] ?? [];
        $connector = $session['connector'] ?? [];
        if (!is_array($location) || !is_array($connector)) continue;
        $locationId = $location['_id'] ?? null;
        $connectorId = $connector['_id'] ?? null;
        $direct = is_string($locationId) && is_string($connectorId)
            ? ($byId[$locationId . ':' . $connectorId] ?? []) : [];
        if ($direct) {
            $candidates = $direct;
        } else {
            $evseRef = evionSocText($session['evse']['physicalReference'] ?? null);
            $pointRef = evionSocText($session['chargePoint']['physicalReference'] ?? null);
            if ($evseRef !== '' && $pointRef !== '' && $evseRef !== $pointRef) continue;
            $key = evionSocMatchKey($location, $evseRef !== '' ? $evseRef : $pointRef, $connector['standard'] ?? null);
            $candidates = $key !== null ? ($byPhysical[$key] ?? []) : [];
        }
        if (count($candidates) !== 1) {
            if ($direct || count($candidates) !== 2) continue;
            $dualKey = evionSessionDualKey($session);
            $seq = evionSessionSequence($session);
            $candidate = $dualKey !== null && $seq !== null ? ($dual[$dualKey][$seq] ?? null) : null;
            if ($candidate === null || !in_array($candidate, $candidates, true)) continue;
            $candidates = [$candidate];
        }
        $id = $candidates[0];
        if (count($byId[$id]) !== 1) continue;
        if (isset($seen[$id])) {
            unset($percentages[$id]); // Conflicting active sessions: fail closed.
            continue;
        }
        $seen[$id] = true;
        $soc = $session['soc'] ?? $session['socEnd'] ?? null;
        if (is_numeric($soc) && is_finite((float) $soc) && (float) $soc >= 0 && (float) $soc <= 100) {
            $percentages[$id] = (float) $soc;
        }
    }
    return $percentages;
}

function evionActivePercentages(array $rows): array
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
    try {
        $confirmation = evionCatalog(8);
    } catch (Throwable $error) {
        $confirmation = [];
    }
    return evionMatchPercentages($rows, $sessions, $confirmation);
}

function evionCatalog(int $timeout = 15): array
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
        CURLOPT_TIMEOUT => $timeout,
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
    return $rows;
}

function evionStations(): array
{
    $rows = evionCatalog();
    // Session endpoint may be unavailable independently; station statuses still load.
    try {
        $activePercentages = evionActivePercentages($rows);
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
                    'percentage' => in_array($status, ['CHARGING', 'OCCUPIED'], true) && $ocppStatus === 'CHARGING' && !$emergency
                        ? ($activePercentages[(string) ($row['_id'] ?? '') . ':' . (string) ($connector['_id'] ?? '')] ?? null) : null,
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

const WEWAY_TOKEN_PATH = '/home/g143326/.weway-api-token';

function wewayToken(): string
{
    $env = getenv('WEWAY_API_TOKEN');
    return trim($env !== false ? $env : (string) @file_get_contents(WEWAY_TOKEN_PATH));
}


// WeWay returns a full array in repeated identities= query order.
function wewayEvent(array $event, array &$snapshots): void
{
    if (count($event) !== count($snapshots)) return;
    $next = [];
    foreach (array_keys($snapshots) as $index => $identity) {
        $row = $event[$index] ?? null;
        if (!is_array($row) || !is_bool($row['online'] ?? null)
            || ($row['identity'] ?? $identity) !== $identity) return;
        $next[$identity] = $row;
    }
    $snapshots = $next;
}

function wewayPercentage(array $data, $id, string $status, bool $active): ?float
{
    if (!$active || $status !== 'CHARGING' || !is_numeric($id)
        || !in_array($data['online'] ?? true, [true, 1, '1', 'true'], true)
        || !in_array($data[$id] ?? null, ['Charging', 'CHARGING'], true)) return null;
    $value = $data[$id . '_percentage'] ?? null;
    return is_numeric($value) && $value >= 0 && $value <= 100 ? (float) $value : null;
}

function wewaySnapshots(array $rows, bool $diagnose = false): array
{
    $token = wewayToken();
    if ($token === '' || preg_match('/[\r\n]/', $token)) return [];
    $snapshots = [];
    foreach ($rows as $row) {
        if (!empty($row['identity']) && !empty($row['online'])) $snapshots[$row['identity']] = null;
    }
    if (!$snapshots) return [];
    $query = implode('&', array_map(static fn ($id) => 'identities=' . rawurlencode((string) $id), array_keys($snapshots)));
    $curl = curl_init('https://users.weway.tech/api/v1/stations/connector-statuses/?' . $query);
    $buffer = '';
    $received = null;
    curl_setopt_array($curl, [
        CURLOPT_HTTPHEADER => ['Accept: text/event-stream', 'Authorization: bearer ' . $token],
        CURLOPT_CONNECTTIMEOUT_MS => $diagnose ? 4000 : 2000,
        CURLOPT_TIMEOUT_MS => $diagnose ? 10000 : 4500,
        CURLOPT_WRITEFUNCTION => static function ($handle, $chunk) use (&$buffer, &$received, $snapshots) {
            if (strlen($buffer) + strlen($chunk) > 524288) return 0;
            $buffer .= $chunk;
            if (preg_match('/\r?\n\r?\n/', $buffer)) {
                $parsed = wewayParseStream($buffer, $snapshots);
                if (!in_array(null, $parsed, true)) {
                    $received = $parsed;
                    return 0; // Stop the persistent SSE connection at the first valid snapshot.
                }
            }
            return strlen($chunk);
        },
    ]);
    $complete = curl_exec($curl);
    $code = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $errno = curl_errno($curl);
    curl_close($curl);
    $parsed = $code === 200 ? ($received ?? wewayParseStream($buffer, $snapshots, (bool) $complete)) : [];
    $valid = $parsed && !in_array(null, $parsed, true);
    if ($diagnose) {
        // No response bodies, URLs or headers in terminal output.
        $reason = match (true) {
            $valid => 'OK',
            $code === 401 => 'authentication rejected',
            $code === 403 => 'access denied',
            $code === 422 => 'request rejected',
            $code === 429 => 'rate limited',
            $code !== 0 && $code !== 200 => 'HTTP error',
            $errno === 28 && !$buffer => 'timeout before data',
            !$buffer => 'empty response',
            default => 'no complete matching snapshot',
        };
        printf("WeWay HTTP %d | %s | bytes=%d | stations=%d/%d | curl=%d\n",
            $code, $reason, strlen($buffer), $valid ? count($parsed) : 0, count($snapshots),
            $received !== null && $errno === 23 ? 0 : $errno);
    }
    return $valid ? $parsed : [];
}

function wewayParseStream(string $buffer, array $snapshots, bool $complete = false): array
{
    if ($complete && is_array($json = json_decode($buffer, true))) {
        wewayEvent($json, $snapshots);
    } else {
        $frames = explode("\n\n", str_replace("\r\n", "\n", $buffer));
        array_pop($frames); // A timeout can split the last event.
        foreach ($frames as $frame) {
            preg_match_all('/^data: *(.*)$/m', $frame, $parts);
            $json = json_decode(implode("\n", $parts[1]), true);
            if (is_array($json)) wewayEvent($json, $snapshots);
        }
    }
    return $snapshots;
}

// Compare two permutations before enabling a new server configuration.
// Neither the token nor station/session details are printed.
function wewayOrderCheck(array $first, array $second): bool
{
    if (count($first) < 2 || array_keys($first) !== array_reverse(array_keys($second))) return false;
    $signatures = [];
    foreach ($first as $id => $row) {
        if (!is_array($row) || !is_array($second[$id] ?? null)) return false;
        $a = array_filter($row, 'is_int', ARRAY_FILTER_USE_KEY);
        $b = array_filter($second[$id], 'is_int', ARRAY_FILTER_USE_KEY);
        ksort($a);
        ksort($b);
        if (!$a || $a !== $b) return false;
        $signatures[] = $a;
    }
    return $signatures !== array_reverse($signatures);
}

function wewayCatalog(): array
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
    return $rows;
}

function wewayStations(): array
{
    $rows = wewayCatalog();
    $snapshots = wewaySnapshots($rows);
    return wewayNormalize($rows, $snapshots);
}

function wewayNormalize(array $rows, array $snapshots): array
{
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
                    'status' => $portStatus,
                    'percentage' => wewayPercentage($snapshots[$row['identity'] ?? ''] ?? [],
                        $connector['ocpp_16_id'] ?? null, $portStatus, $active),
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
            if ($key === 'spark-v4') error_log('SPARK catalog refresh failed: ' . get_class($error) . ' code=' . (int) $error->getCode());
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

// The worker runs every minute; leave room for request latency between ticks.
const EVION_CACHE_TTL = 45;
const SPARK_CACHE_TTL = 105;

function loadStationProvider(string $network, int $ttl = 300): array
{
    if ($network === 'evion') $ttl = min($ttl, EVION_CACHE_TTL);
    if ($network === 'charge24') return ['stations' => [], 'source' => 'disabled', 'updatedAt' => null, 'error' => null];
    if ($network === 'redpay') {
        $token = redpay_token();
        if (!redpay_enabled() || $token === '') {
            return ['stations'=>[], 'source'=>'disabled', 'updatedAt'=>null, 'error'=>null];
        }
        return loadCached('redpay', static fn (): array => redpay_stations($token), null, REDPAY_MIN_INTERVAL);
    }
    if ($network === 'spark') {
        $ttl = min($ttl, SPARK_CACHE_TTL);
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
    if ($network === 'charge24' || ($network === 'redpay' && (!redpay_enabled() || redpay_token() === ''))) {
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
    if (in_array($argv[1] ?? '', ['--check-weway', '--enable-weway'], true)) {
        $enable = $argv[1] === '--enable-weway';
        if ($enable) {
            $input = trim((string) fgets(STDIN));
            $input = preg_replace('/^Bearer\s+/i', '', $input);
            if (!$input || preg_match('/\s/', $input) || !putenv('WEWAY_API_TOKEN=' . $input)) exit(2);
        }
        if (wewayToken() === '') {
            fwrite(STDERR, "WEWAY_API_TOKEN missing\n");
            exit(2);
        }
        $rows = wewayCatalog();
        $first = wewaySnapshots($rows, true);
        if (!$first) exit(1);
        $second = wewaySnapshots(array_reverse($rows), true);
        if (!$second) exit(1);
        if (!wewayOrderCheck($first, $second)) {
            fwrite(STDERR, "WeWay snapshots differ or order is ambiguous. Retrying once.\n");
            $first = wewaySnapshots($rows, true);
            if (!$first || !wewayOrderCheck($first, $second)) {
                fwrite(STDERR, "WeWay order still unverified. Token not saved.\n");
                exit(1);
            }
            $second = $first;
        }
        $count = 0;
        foreach (wewayNormalize($rows, $second) as $station) {
            foreach ($station['connectors'] as $port) {
                if ($port['percentage'] !== null) ++$count;
            }
        }
        echo "WeWay order OK. Connectors with SOC: $count\n";
        if (!$count) exit(1);
        if ($enable) {
            umask(0077);
            $tmp = tempnam(dirname(WEWAY_TOKEN_PATH), '.weway-');
            if (!$tmp || dirname($tmp) !== dirname(WEWAY_TOKEN_PATH)
                || file_put_contents($tmp, $input) !== strlen($input)
                || !rename($tmp, WEWAY_TOKEN_PATH)) {
                if ($tmp) @unlink($tmp);
                fwrite(STDERR, "Cannot save WeWay token\n");
                exit(1);
            }
            echo "WeWay enabled\n";
        }
        exit(0);
    }
    if (($argv[1] ?? '') === '--check-evion') {
        try {
            $stations = evionStations();
            $ports = $charging = $soc = 0;
            foreach ($stations as $station) {
                foreach ($station['connectors'] as $port) {
                    $ports++;
                    if (strtoupper((string) ($port['ocppStatus'] ?? '')) === 'CHARGING') $charging++;
                    if ($port['percentage'] !== null) $soc++;
                }
            }
            printf("EVION stations=%d ports=%d charging=%d SOC=%d\n", count($stations), $ports, $charging, $soc);
            exit($soc > 0 ? 0 : 1);
        } catch (Throwable $error) {
            fwrite(STDERR, "EVION check failed\n");
            exit(1);
        }
    }
    if (($argv[1] ?? '') === '--refresh-provider') {
        $network = $argv[2] ?? '';
        if (!in_array($network, ['spark', 'weway', 'evion', 'tazatok', 'redpay'], true)) exit(2);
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

if (($_GET['view'] ?? '') === 'visibility') {
    echo json_encode(hiddenMapNetworks());
    exit;
}
$mapView = ($_GET['view'] ?? null) === 'map';
$cacheOnlyMap = $mapView && stationSharedCacheDirectory() !== null;
$catalogStarted = hrtime(true);
$providerLoader = $cacheOnlyMap ? 'readMapStationProvider' : 'loadStationProvider';
$spark = $providerLoader('spark');
$charge = charge24MapSnapshot((string)@file_get_contents('/home/g143326/charge24/soc.json'), time());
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
$hiddenNetworks = $mapView ? hiddenMapNetworks() : [];
foreach ($hiddenNetworks as $network) {
    switch ($network) {
        case 'spark': $spark['stations'] = []; break;
        case 'weway': $weway['stations'] = []; break;
        case 'evion': $evion['stations'] = []; break;
        case 'tazatok': $tazatok['stations'] = []; break;
        case 'charge24': $charge['stations'] = []; break;
        case 'redpay': $redpayStations = []; break;
    }
}
$stations = array_merge(
    $mapView ? [] : $spark['stations'],
    $charge['stations'], $weway['stations'], $evion['stations'], $tazatok['stations'],
    $mapView ? [] : $redpayStations
);
$sites = array_merge(groupSites($spark['stations']), groupSites($redpayStations));
if ($mapView && !$hiddenNetworks && !$stations && !$sites) http_response_code(503);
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
// Opt-in only. The version covers both group boundaries and row order.
// Never reuse status, tariff, connector or device data from a previous poll.
$compact = $mapView && ($_GET['compact'] ?? '') === '1';
$versionInfo = [];
if ($compact) {
    $fields = array_flip(['id', 'name', 'address', 'lat', 'lng', 'operator']);
    $static = static fn(array $row): array => array_intersect_key($row, $fields);
    $version = hash('sha256', json_encode([
        array_map($static, $sites), array_map($static, $stations),
    ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE));
    $delta = ($_GET['base'] ?? '') === $version;
    $versionInfo = ['baseVersion' => $version, 'delta' => $delta];
    if ($delta) {
        $live = static fn(array $row): object => (object) array_diff_key($row, $fields);
        $sites = array_map($live, $sites);
        $stations = array_map($live, $stations);
    }
}
$catalog = json_encode($versionInfo + [
    'hiddenNetworks' => $hiddenNetworks,
    'stations' => $stations, 'sites' => $sites, 'meta' => ['spark' => $spark, 'charge24' => $charge, 'weway' => $weway, 'evion' => $evion, 'tazatok' => $tazatok, 'redpay' => $redpay],
], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | ($compact ? JSON_UNESCAPED_UNICODE : 0));
if ($cacheOnlyMap) {
    header('Server-Timing: station-cache;dur=' . (int) ((hrtime(true) - $catalogStarted) / 1e6));
}
echo $catalog;
