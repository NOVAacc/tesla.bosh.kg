<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
define('EV_STATIONS_LIBRARY', true);
require_once __DIR__ . '/../public/api/stations.php';

// Run once on the server with the operator-issued credential in the environment.
// Never write the catalog, headers or upstream error text to stdout or the cache.
try {
    if (!charge24Headers()) {
        fwrite(STDERR, "CHARGE24_API_TOKEN missing\n");
        exit(2);
    }
} catch (Throwable $e) {
    fwrite(STDERR, "CHARGE24_API_TOKEN invalid\n");
    exit(2);
}
try {
    $stations = chargeStations();
    $total = $known = 0;
    foreach ($stations as $station) {
        foreach ($station['connectors'] as $connector) {
            ++$total;
            // Offline points receive a synthetic Unavailable during normalization.
            if (!$station['active']) continue;
            $status = strtolower(trim((string) $connector['status']));
            if (in_array($status, [
                'available', 'free', 'occupied', 'charging', 'preparing', 'finishing',
                'suspendedev', 'suspendedevse', 'reserved', 'unavailable', 'faulted',
            ], true)) ++$known;
        }
    }
    echo 'Charge24 stations=' . count($stations) . " connectors=$total recognized_active_statuses=$known" . PHP_EOL;
    if (!$known) {
        fwrite(STDERR, "No recognized connector statuses on active points\n");
        exit(3);
    }
    echo "Catalog received. Account authentication not verified.\n";
    exit(0);
} catch (UnexpectedValueException $e) {
    $reason = 'GraphQL ' . ($e->getCode() ?: 'unknown');
} catch (JsonException $e) {
    $reason = 'invalid JSON';
} catch (RuntimeException $e) {
    $reason = $e->getCode() ? 'HTTP ' . $e->getCode() : 'transport or incomplete catalog';
} catch (Throwable $e) {
    $reason = 'runtime error';
}
fwrite(STDERR, "Charge24 failed: $reason\n");
exit(1);
