<?php
declare(strict_types=1);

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
    return wewayParseStream($buffer, $snapshots, (bool) $complete);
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
