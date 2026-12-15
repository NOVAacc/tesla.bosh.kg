<?php
declare(strict_types=1);

// Only use explicitly identified stations. OCPP IDs repeat across stations.
function wewayEvent(array $event, array &$snapshots): void
{
    if (isset($event[0])) {
        foreach ($event as $row) {
            if (is_array($row) && !isset($row[0])) wewayEvent($row, $snapshots);
        }
        return;
    }
    $data = $event['updated_data'] ?? $event;
    if (!is_array($data)) return;
    $identity = $event['identity'] ?? $event['station_identity'] ?? $data['identity'] ?? null;
    if (is_string($identity)) {
        if (array_key_exists($identity, $snapshots)) $snapshots[$identity] = $data;
        return;
    }
    foreach ($data as $id => $row) {
        if (array_key_exists($id, $snapshots) && is_array($row)) {
            $snapshots[$id] = $row;
        }
    }
}

function wewayPercentage(array $data, $id, string $status, bool $active): ?float
{
    if (!$active || $status !== 'CHARGING' || !is_numeric($id)
        || !in_array($data['online'] ?? true, [true, 1, '1', 'true'], true)
        || !in_array($data[$id] ?? 'Charging', ['Charging', 'CHARGING'], true)) return null;
    $value = $data[$id . '_percentage'] ?? null;
    return is_numeric($value) && $value >= 0 && $value <= 100 ? (float) $value : null;
}

function wewaySnapshots(array $rows): array
{
    $token = trim((string) getenv('WEWAY_API_TOKEN'));
    if ($token === '' || preg_match('/[\r\n]/', $token)) return [];
    $snapshots = [];
    foreach ($rows as $row) {
        if (!empty($row['identity']) && !empty($row['online'])) $snapshots[$row['identity']] = null;
    }
    if (!$snapshots) return [];
    $query = implode('&', array_map(static fn ($id) => 'identities=' . rawurlencode((string) $id), array_keys($snapshots)));
    $curl = curl_init('https://users.weway.tech/api/v1/stations/connector-statuses/?' . $query);
    $buffer = '';
    curl_setopt_array($curl, [
        CURLOPT_HTTPHEADER => ['Accept: text/event-stream', 'Authorization: Bearer ' . $token],
        CURLOPT_CONNECTTIMEOUT_MS => 1200,
        CURLOPT_TIMEOUT_MS => 3000,
        CURLOPT_WRITEFUNCTION => static function ($handle, $chunk) use (&$buffer) {
            if (strlen($buffer) + strlen($chunk) > 524288) return 0;
            $buffer .= $chunk;
            return strlen($chunk);
        },
    ]);
    $complete = curl_exec($curl);
    $code = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($code !== 200) return [];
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
