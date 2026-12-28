<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && is_file(__DIR__.'/traffic-monitor.php')) require_once __DIR__.'/traffic-monitor.php';

function stationSharedCacheDirectory(): ?string
{
    // On Fornex, PHP-FPM and cron run under the same account. A private
    // directory keeps their snapshots shared across worker releases.
    $shared = '/home/g143326/.tesla-station-cache';
    return is_dir($shared) && is_writable($shared) ? $shared : null;
}

function cachePath(string $key): string
{
    // Older snapshots ignored offline points and can report false availability.
    if ($key === 'charge24') $key = 'charge24-v2';
    $shared = stationSharedCacheDirectory();
    if ($shared !== null) return "$shared/$key.json";
    return sys_get_temp_dir() . '/tesla-map-' . hash('sha256', __DIR__) . "-$key.json";
}

function readCache(string $path): ?array
{
    $data = json_decode((string) @file_get_contents($path), true);
    return is_array($data) && isset($data['checkedAt']) ? $data : null;
}

function sparkSiteId(array $station): string
{
    $address = preg_replace('/\s+/u', ' ', trim($station['address'] ?? '')) ?? '';
    $address = function_exists('mb_strtolower') ? mb_strtolower($address, 'UTF-8') : strtolower($address);
    return $address !== '' ? "spark:site:$address" : $station['id'];
}

function stationSiteId(array $station): string
{
    if (str_starts_with($station['id'], 'spark:')) return sparkSiteId($station);
    return $station['siteId'] ?? $station['id'];
}

function cachedStationAddress(string $id): ?string
{
    static $addresses = [];
    $network = strstr($id, ':', true);
    $key = ['spark'=>'spark-v4', 'charge24'=>'charge24', 'weway'=>'weway', 'evion'=>'evion', 'tazatok'=>'tazatok', 'redpay'=>'redpay'][$network] ?? null;
    if ($key === null) return null;
    if (!isset($addresses[$key])) {
        $addresses[$key] = [];
        $cache = readCache(cachePath($key));
        foreach ($cache['stations'] ?? [] as $station) {
            $address = trim($station['address'] ?? '');
            if ($address === '') continue;
            $addresses[$key][$station['id']] = $address;
            $addresses[$key][stationSiteId($station)] ??= $address;
        }
    }
    return $addresses[$key][$id] ?? (str_starts_with($id, 'spark:site:') ? substr($id, 11) : null);
}

const MAP_NETWORKS = ['spark'=>'SPARK KG','weway'=>'WeWay','evion'=>'EVION','tazatok'=>'TazaTok','charge24'=>'Charge24','redpay'=>'RedPay'];

function hiddenMapNetworks(): array
{
    return array_values(array_filter(array_keys(MAP_NETWORKS),
        static fn(string $key): bool => is_file(cachePath('map-hidden-'.$key))));
}

function setMapVisibility(string $network, bool $visible): void
{
    if (!isset(MAP_NETWORKS[$network])) throw new InvalidArgumentException();
    $path = cachePath('map-hidden-'.$network);
    if ($visible ? (is_file($path) && !@unlink($path)) : @file_put_contents($path, 'true', LOCK_EX) === false) {
        throw new RuntimeException('Cannot update map visibility');
    }
}
