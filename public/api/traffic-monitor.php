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

function bc_report(string $dir, int $now): array
{
    $current = intdiv($now,3600);
    $out = ['minute'=>0,'hour'=>0,'days'=>[],'routes'=>[],'platforms'=>[],'results'=>[],'sources'=>[],'peak'=>0];
    for ($h=$current; $h>$current-BC_TRAFFIC_HOURS; --$h) {
        $path=$dir.'/'.($h%BC_TRAFFIC_HOURS);
        if (!is_file($path)) continue;
        $data=json_decode((string)@file_get_contents($path),true);
        if (($data['hour']??null)!==$h || empty($data['minutes'])) continue;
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


// Separate fixed-minute buckets for public reads. Never trust forwarded headers.
const BC_READS = ['stations.php','station-usage.php'];

function bc_policy(string $dir): array
{
    $p=json_decode((string)@file_get_contents($dir.'/policy.json'),true);
    if (!is_int($p['limit']??null) || $p['limit']<60 || $p['limit']>6000)
        return ['limit'=>300,'active'=>false];
    return ['limit'=>$p['limit'],'active'=>($p['active']??false)===true];
}

function bc_save_policy(string $dir, array $form): bool
{
    $limit=filter_var($form['limit']??null,FILTER_VALIDATE_INT);
    if ($limit<60 || $limit>6000 || !in_array($form['mode']??null,['observe','active'],true)) return false;
    $json=json_encode(['limit'=>$limit,'active'=>$form['mode']==='active']);
    $tmp=$dir.'/policy-'.bin2hex(random_bytes(8));
    if (@file_put_contents($tmp,$json)===strlen($json) && @rename($tmp,$dir.'/policy.json')) return true;
    @unlink($tmp);
    return false;
}

function bc_guard(string $dir,int $now,string $route,array $server): int
{
    if (!in_array($route,BC_READS,true) || ($server['REQUEST_METHOD']??'')!=='GET') return 0;
    $secret=(string)@file_get_contents($dir.'/key');
    if (strlen($secret)!==32) return 0;
    $id=bc_source($server['REMOTE_ADDR']??'',intdiv($now,3600),$secret);
    if ($id==='other') return 0;
    $policy=bc_policy($dir);
    $minute=intdiv($now,60);
    $path=$dir.'/reads-'.$id[0];
    $lock=@fopen($path.'.lock','c');
    if (!$lock) return 0;
    try {
        if (!flock($lock,LOCK_EX|LOCK_NB)) return 0;
        $rows=json_decode((string)@file_get_contents($path),true);
        if (!is_array($rows)) $rows=[];
        $key=$id.'/'.$route;
        if (!isset($rows[$key]) && count($rows)>=256) {
            foreach ($rows as $k=>$row) if ($row['minute']<$minute-1) unset($rows[$k]);
            if (count($rows)>=256) return 0;
        }
        $row=$rows[$key]??[];
        if (($row['minute']??null)!==$minute) {
            $row=['minute'=>$minute,'count'=>0,'blocked'=>0,'limit'=>$policy['limit']];
        }
        $row['count']++;
        $row['limit']=$policy['limit'];
        $deny=$policy['active'] && $row['count']>$policy['limit'];
        if ($deny) $row['blocked']++;
        $rows[$key]=$row;
        $json=json_encode($rows,JSON_THROW_ON_ERROR);
        if (@file_put_contents($path.'.tmp',$json)!==strlen($json) || !@rename($path.'.tmp',$path)) return 0;
        return $deny ? 60-$now%60 : 0;
    } finally {
        fclose($lock);
    }
}

function bc_read_summary(string $dir,int $now): array
{
    $out=array_fill_keys(BC_READS,['peak'=>0,'alerts'=>0,'blocked'=>0]);
    foreach (str_split('0123456789abcdef') as $suffix) {
        $rows=json_decode((string)@file_get_contents($dir.'/reads-'.$suffix),true);
        if (!is_array($rows)) continue;
        foreach ($rows as $key=>$row) {
            $route=explode('/',$key)[1]??'';
            if (!isset($out[$route]) || ($row['minute']??null)!==intdiv($now,60)) continue;
            $out[$route]['peak']=max($out[$route]['peak'],(int)$row['count']);
            if ($row['count']>$row['limit']) $out[$route]['alerts']++;
            $out[$route]['blocked']+=(int)$row['blocked'];
        }
    }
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
    try {
        $retry=bc_guard(BC_TRAFFIC_DIR,time(),basename($_SERVER['SCRIPT_FILENAME']),$_SERVER);
    } catch (Throwable $ignored) {
        $retry=0;
    }
    if ($retry>0) {
        http_response_code(429);
        header('Cache-Control: no-store');
        header('Retry-After: '.$retry);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error'=>'Слишком много запросов','retryAfter'=>$retry]);
        exit;
    }
}
