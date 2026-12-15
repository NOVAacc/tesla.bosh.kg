<?php
declare(strict_types=1);

// The stream is partial: never replace the full catalog with its documents.
function charge24ApplyStream(array $cached, array $records, int $nowMs): array
{
    $stations = array_column($cached['stations'] ?? [], null, 'id');
    $fresh = 0;
    $latest = 0;
    foreach ($records as $record) {
        $row = $record['row'] ?? null;
        if (!is_array($record) || !is_array($row) || !is_string($row['id'] ?? null) || $row['id'] === ''
            || !is_numeric($row['updatedAt'] ?? null) || !is_numeric($record['observedAt'] ?? null)) continue;
        $updated = (float) $row['updatedAt'];
        $observed = (float) $record['observedAt'];
        if ($updated > $nowMs + 30000 || $observed > $nowMs + 30000
            || $nowMs - min($updated, $observed) > 360000) continue;
        $id = 'charge24:' . $row['id'];
        // Do not replace a newer successful HTTP catalog snapshot.
        $catalogTime = (strtotime($cached['updatedAt'] ?? '') ?: 0) * 1000;
        if (($cached['source'] ?? null) === 'live' && empty($cached['error'])
            && $catalogTime > $observed && isset($stations[$id])) continue;
        if (($row['deleted'] ?? false) === true) {
            // A partial subscription cannot establish full catalog membership.
            // Keep the existing location, but never advertise a deleted point as free.
            if (isset($stations[$id])) {
                $stations[$id] = clearStationAvailability([$stations[$id]])[0];
                $stations[$id]['active'] = false;
            }
            continue;
        }
        $lat = $row['lat'] ?? $row['data']['latitude'] ?? null;
        $lng = $row['lng'] ?? $row['data']['longitude'] ?? null;
        if (!is_numeric($lat) || !is_numeric($lng) || $lat < 39 || $lat > 44 || $lng < 69 || $lng > 81
            || ($row['data']['countryCode'] ?? 'KG') !== 'KG'
            || !is_string($row['name'] ?? null) || !is_array($row['connectors'] ?? null)) continue;
        $active = ($row['isOpen'] ?? null) === true && strtolower((string) ($row['status'] ?? '')) === 'active';
        $ports = [];
        foreach ($row['connectors'] as $port) {
            if (!is_array($port) || !isset($port['connectorId']) || !is_scalar($port['connectorId'])) continue;
            if (!is_string($port['status'] ?? null)) continue;
            $status = $active ? (string) ($port['status'] ?? 'UNKNOWN') : 'Unavailable';
            $percent = $port['data']['percentage'] ?? null;
            $ports[(string) $port['connectorId']] = [
                'id' => (string) $port['connectorId'],
                'type' => $port['data']['name'] ?? null,
                'status' => $status,
                'percentage' => strtolower($status) === 'charging' && is_numeric($percent)
                    && $percent >= 0 && $percent <= 100 ? (float) $percent : null,
                'available' => strtolower($status) === 'available',
            ];
        }
        if (!$ports) continue;
        $stations[$id] = stationWithConnectors([
            'id' => $id, 'operator' => 'Charge24',
            'name' => $row['name'], 'address' => $row['data']['address'] ?? $row['locationGroup']['address'] ?? '',
            'lat' => (float) $lat, 'lng' => (float) $lng, 'active' => $active, 'blocked' => false,
            'powerKw' => $row['data']['tariffPower'] ?? null, 'price' => $row['data']['tariffPrice'] ?? null,
            'streamUpdatedAt' => gmdate(DATE_ATOM, (int) ($updated / 1000)),
        ], array_values($ports));
        $fresh++;
        $latest = max($latest, $updated);
    }
    $cached['stations'] = array_values($stations);
    if ($fresh) {
        $cached['stream'] = ['source' => 'streamPoint', 'partial' => true, 'count' => $fresh,
            'updatedAt' => gmdate(DATE_ATOM, (int) ($latest / 1000))];
    }
    return $cached;
}

function charge24ReadStream(array $cached): array
{
    if (getenv('CHARGE24_STREAM_ENABLED') !== '1') return $cached;
    $dir = stationSharedCacheDirectory();
    if ($dir === null) return $cached;
    $path = $dir . '/charge24-stream.json';
    if (!is_file($path) || filesize($path) > 10000000) return $cached;
    $payload = json_decode((string) @file_get_contents($path), true);
    if (($payload['version'] ?? null) !== 1 || !is_array($payload['records'] ?? null)) return $cached;
    return charge24ApplyStream($cached, $payload['records'], (int) floor(microtime(true) * 1000));
}
