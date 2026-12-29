<?php
declare(strict_types=1);
require_once __DIR__.'/account-bootstrap.php';
require_once __DIR__.'/station-cache.php';

const REDPAY_MIN_INTERVAL = 60;
const REDPAY_MAX_AGE = 90;

function redpay_token(): string
{
    return trim((string) (getenv('RP_TOKEN') ?: (ev_config()['RP_TOKEN'] ?? '')));
}

function redpay_enabled(): bool
{
    return trim((string) @file_get_contents(cachePath('redpay-disabled'))) !== '1';
}

function redpay_stations(string $token): array
{
    $retryAfter = null;
    $curl = curl_init('https://rp.happy.kg/api/v1/ev/locations');
    curl_setopt_array($curl, [
        CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$token, 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $header) use (&$retryAfter): int {
            if (stripos($header, 'Retry-After:') === 0) $retryAfter = trim(substr($header, 12));
            return strlen($header);
        },
    ]);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($status === 429 || $status === 503) {
        $wait = ctype_digit($retryAfter ?? '') ? (int) $retryAfter : max(0, (strtotime($retryAfter ?? '') ?: 0) - time());
        throw new RedPayException('HTTP '.$status, max(300, min(86400, $wait)));
    }
    if ($body === false || $status !== 200) {
        throw new RedPayException($status ? 'HTTP '.$status : 'Ошибка соединения / таймаут',
            in_array($status, [401, 403], true) ? 300 : 60);
    }
    try {
        return normalizeRedpay(json_decode($body, true, 512, JSON_THROW_ON_ERROR));
    } catch (Throwable $error) {
        throw new RedPayException('Некорректный ответ API', 60);
    }
}

final class RedPayException extends RuntimeException
{
    public function __construct(string $message, public readonly int $retryDelay)
    {
        parent::__construct($message);
    }
}

function redpay_id(mixed $value): string
{
    if ((!is_string($value) && !is_int($value)) || $value === '' || strlen((string) $value) > 100) {
        throw new UnexpectedValueException('Invalid RedPay ID');
    }
    return rawurlencode((string) $value);
}

function normalizeRedpay(array $data): array
{
    $locations = $data['locations'] ?? null;
    if (($data['success'] ?? false) !== true || !is_array($locations)
        || count($locations) !== ($data['total'] ?? null)) {
        throw new UnexpectedValueException('Incomplete RedPay catalog');
    }
    $stations = $seenLocations = [];
    foreach ($locations as $location) {
        // RedPay's equipment test site is not a public charging location.
        if (preg_match('/^\s*Служебная\s*[-–—]\s*проверка\s+оборудования\s*$/iu', (string) ($location['name'] ?? ''))) {
            continue;
        }
        $siteId = 'redpay:site:'.redpay_id($location['id'] ?? null);
        $lat = $location['coordinates']['latitude'] ?? null;
        $lng = $location['coordinates']['longitude'] ?? null;
        if (isset($seenLocations[$siteId]) || !is_numeric($lat) || !is_numeric($lng)
            || abs((float) $lat) > 90 || abs((float) $lng) > 180 || !is_array($location['stations'] ?? null)) {
            throw new UnexpectedValueException('Invalid RedPay location');
        }
        $seenLocations[$siteId] = true;
        $name = $location['name'] ?? 'RedPay';
        foreach ($location['stations'] as $row) {
            $sourceId = redpay_id($location['id']).':'.redpay_id($row['id'] ?? null);
            $id = 'redpay:station:'.$sourceId;
            if (isset($stations[$id]) || !is_array($row['connectors'] ?? null)) {
                throw new UnexpectedValueException('Invalid RedPay station');
            }
            $price = $row['tariff']['price_per_kwh'] ?? null;
            $tariff = is_numeric($price) && $price >= 0 && ($row['tariff']['currency'] ?? null) === 'KGS'
                ? ['type'=>'PER_E', 'currency'=>'KGS', 'amount'=>(float) $price,
                    'sessionFee'=>$row['tariff']['session_fee'] ?? null] : null;
            $connectors = [];
            foreach ($row['connectors'] as $port) {
                $number = $port['connector_number'] ?? null;
                $portId = $id.':port:'.redpay_id($number);
                $status = match ($port['status'] ?? null) {
                    'available' => 'AVAILABLE',
                    'charging' => 'CHARGING',
                    'suspended' => 'SUSPENDEDEV',
                    'occupied', 'preparing', 'finishing', 'reserved', 'faulted', 'unavailable' => strtoupper($port['status']),
                    default => 'UNKNOWN',
                };
                if (!empty($port['emergency_stop'])) $status = 'FAULTED';
                $type = strtoupper(trim((string) ($port['connector_type'] ?? '')));
                $power = $port['power_kw'] ?? null;
                $progress = $port['current_progress'] ?? null;
                $percentage = in_array($status, ['CHARGING', 'OCCUPIED'], true)
                    && is_numeric($progress) && $progress >= 0 && $progress <= 100 ? (float) $progress : null;
                $connector = [
                    'id'=>$portId, 'connectorId'=>$number,
                    'type'=>in_array($type, ['GBT', 'GB/T'], true) ? 'GB/T' : ($type ?: null),
                    'status'=>$status, 'available'=>$status === 'AVAILABLE',
                    'percentage'=>$percentage, 'lastStatusUpdate'=>$port['last_status_update'] ?? null,
                    'powerKw'=>is_numeric($power) && $power > 0 ? (float) $power : null,
                    'tariff'=>$tariff,
                ];
                $previous = $connectors[$portId] ?? null;
                if ($previous !== null && $previous !== $connector) {
                    // Conflicting records cannot confirm availability or a release.
                    $connector['status'] = 'UNKNOWN';
                    $connector['available'] = false;
                    $connector['percentage'] = null;
                    $connector['lastStatusUpdate'] = null;
                    if ($previous['type'] !== $connector['type']) $connector['type'] = null;
                    if ($previous['powerKw'] !== $connector['powerKw']) $connector['powerKw'] = null;
                }
                $connectors[$portId] = $connector;
            }
            $power = $row['power_capacity'] ?? null;
            $stations[$id] = stationWithConnectors([
                'id'=>$id, 'siteId'=>$siteId, 'siteName'=>$name, 'sourceId'=>$sourceId,
                'seqNo'=>$row['display_code'] ?? $row['station_number'] ?? null,
                'operator'=>'RedPay', 'name'=>$name, 'address'=>$location['address'] ?? '',
                'lat'=>(float) $lat, 'lng'=>(float) $lng, 'active'=>true, 'blocked'=>false,
                'powerKw'=>is_numeric($power) && $power > 0 ? (float) $power : null,
                'supportedConnectorTypes'=>array_values(array_unique(array_filter(array_column($connectors, 'type')))),
                'occupiedConnectors'=>count(array_filter($connectors, static fn (array $port): bool =>
                    in_array($port['status'], ['OCCUPIED','CHARGING','PREPARING','FINISHING','SUSPENDEDEV','RESERVED'], true))),
            ], array_values($connectors));
        }
    }
    return ['stations'=>array_values($stations), 'locationCount'=>count($seenLocations),
        'connectorCount'=>array_sum(array_column($stations, 'totalConnectors'))];
}

function redpay_set_enabled(bool $enabled): void
{
    $path = cachePath('redpay-disabled');
    $temp = tempnam(dirname($path), 'redpay-');
    if ($temp === false) throw new RuntimeException('Settings storage unavailable');
    try {
        if (file_put_contents($temp, $enabled ? '0' : '1') === false || !rename($temp, $path)) {
            throw new RuntimeException('Settings storage unavailable');
        }
    } finally {
        if (is_file($temp)) unlink($temp);
    }
}
