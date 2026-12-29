<?php
declare(strict_types=1);

// Only the public entry point counts. Included providers and CLI workers never do.
const BC_ROUTES = [
    'stations.php'=>'Карта', 'station-usage.php'=>'История',
    'connector-alerts.php'=>'Радар', 'smart-search.php'=>'Умный поиск',
    'account.php'=>'Кабинет',
];
const BC_TRAFFIC_DIR = '/home/g143326/.bosh-traffic';
const BC_TRAFFIC_HOURS = 168;

function bc_platform(array $server): string
{
    return match ($server['HTTP_ORIGIN'] ?? '') {
        'capacitor://localhost'=>'iOS', 'https://localhost','http://localhost'=>'Android',
        'https://tesla.bosh.kg'=>'Web',
        default=>str_starts_with($server['HTTP_REFERER'] ?? '', 'https://tesla.bosh.kg/') ? 'Web' : 'unknown',
    };
}

function bc_source(string $ip, int $hour, string $secret): string
{
    $addr = @inet_pton($ip);
    if (!$addr) return 'other';
    return substr(hash_hmac('sha256', intdiv($hour+6,24).'|'.$addr, $secret),0,16);
}

function bc_count(array &$data, int $minute, string $route, string $platform, string $source, int $status): void
{
    $hour = intdiv($minute,60);
    if (($data['hour'] ?? null) !== $hour) $data = ['hour'=>$hour,'sources'=>[]];
    $result = match(true) {
        $status >= 500=>'server', $status === 429=>'limited',
        $status === 401 || $status === 403=>'auth', $status >= 400=>'client', default=>'ok'
    };
    foreach (['minutes'=>$minute%60,'routes'=>$route,'platforms'=>$platform,'results'=>$result] as $group=>$key) {
        $data[$group][$key] = ($data[$group][$key] ?? 0)+1;
    }
    if (!isset($data['sources'][$source]) && count($data['sources'])>=512) $source='other';
    $row = $data['sources'][$source] ?? [0,-1,0,0];
    $rate = $row[1] === $minute ? $row[2]+1 : 1;
    $data['sources'][$source] = [$row[0]+1,$minute,$rate,max($row[3],$rate)];
}

function bc_record(string $dir, int $now, string $route, array $server, int $status): void
{
    if (!is_dir($dir) && !@mkdir($dir,0700) && !is_dir($dir)) return;
    $key = $dir.'/key';
    if (!is_file($key) && ($fp = @fopen($key,'xb'))) {
        @chmod($key,0600);
        fwrite($fp,random_bytes(32));
        fclose($fp);
    }
    $secret = @file_get_contents($key);
    if (strlen((string)$secret)!==32) return;
    $hour = intdiv($now,3600);
    $source = bc_source($server['REMOTE_ADDR'] ?? '',$hour,$secret);
    $path = $dir.'/'.($hour%BC_TRAFFIC_HOURS);
    $fp = @fopen($path.'.lock','c');
    if (!$fp) return;
    try {
        if (!flock($fp,LOCK_EX|LOCK_NB)) return;
        $data = json_decode((string)@file_get_contents($path),true);
        if (!is_array($data)) $data=[];
        if (($data['hour'] ?? 0)>$hour) return;
        bc_count($data,intdiv($now,60),$route,bc_platform($server),$source,$status);
        $json = json_encode($data,JSON_THROW_ON_ERROR);
        if (@file_put_contents($path.'.tmp',$json)===strlen($json)) @rename($path.'.tmp',$path);
    } finally {
        fclose($fp);
    }
}

function bc_valid_hour(array $data): bool
{
    foreach (['minutes','routes','platforms','results'] as $group) {
        if (!is_array($data[$group] ?? null)) return false;
        foreach ($data[$group] as $value) {
            if (!is_int($value) || $value < 0) return false;
        }
    }
    if (!$data['minutes'] || !is_array($data['sources'] ?? null)) return false;
    foreach ($data['sources'] as $row) {
        if (!is_array($row) || !is_int($row[0] ?? null) || !is_int($row[3] ?? null)) return false;
    }
    return true;
}

function bc_report(string $dir, int $now): array
{
    $current = intdiv($now,3600);
    $out = ['minute'=>0,'hour'=>0,'days'=>[],'routes'=>[],'platforms'=>[],'results'=>[],'sources'=>[],'peak'=>0,'skipped'=>0];
    for ($h=$current; $h>$current-BC_TRAFFIC_HOURS; --$h) {
        $path=$dir.'/'.($h%BC_TRAFFIC_HOURS);
        if (!is_file($path)) continue;
        $data=json_decode((string)@file_get_contents($path),true);
        if (!is_array($data) || !is_int($data['hour'] ?? null)) {
            ++$out['skipped'];
            continue;
        }
        if ($data['hour'] !== $h) continue;
        if (!bc_valid_hour($data)) {
            ++$out['skipped'];
            continue;
        }
        $day=gmdate('Y-m-d',($h+6)*3600);
        $count=array_sum($data['minutes']);
        $out['days'][$day]=($out['days'][$day]??0)+$count;
        if ($h===$current) {
            $out['minute']=$data['minutes'][intdiv($now,60)%60]??0;
            $out['hour']=$count;
        }
        if (intdiv($h+6,24)!==intdiv($current+6,24)) continue;
        $out['peak']=max($out['peak'],max($data['minutes']));
        foreach (['routes','platforms','results'] as $group) {
            foreach ($data[$group] as $k=>$v) $out[$group][$k]=($out[$group][$k]??0)+$v;
        }
        foreach ($data['sources'] as $id=>$r) {
            if ($id==='other') continue;
            $out['sources'][$id]=[($out['sources'][$id][0]??0)+$r[0],max($out['sources'][$id][1]??0,$r[3])];
        }
    }
    arsort($out['sources']);
    return $out;
}

if (PHP_SAPI!=='cli' && isset(BC_ROUTES[basename($_SERVER['SCRIPT_FILENAME']??'')])) {
    register_shutdown_function(static function (): void {
        try {
            bc_record(BC_TRAFFIC_DIR,time(),basename($_SERVER['SCRIPT_FILENAME']),$_SERVER,(int)http_response_code());
        } catch (Throwable $ignored) {
            // Telemetry must never change the API response.
        }
    });
}
