<?php
declare(strict_types=1);
require_once __DIR__.'/../public/api/traffic-monitor.php';
function trafficCheck(bool $ok): void {
    if (!$ok) throw new RuntimeException('Traffic monitoring check failed');
}
$dir=sys_get_temp_dir().'/traffic-'.bin2hex(random_bytes(10));
$server=['REMOTE_ADDR'=>'192.0.2.1','HTTP_ORIGIN'=>'capacitor://localhost','HTTP_COOKIE'=>'never-store','REQUEST_URI'=>'/api/stations.php?private=never-store'];
$t=strtotime('2026-12-28 23:59:00 +0600');
try {
    foreach ([200,403,429,503] as $status) bc_record($dir,$t,'stations.php',$server,$status);
    $report=bc_report($dir,$t);
    trafficCheck($report['minute']===4 && $report['hour']===4 && $report['platforms']['iOS']===4);
    trafficCheck($report['results']===['ok'=>1,'auth'=>1,'limited'=>1,'server'=>1]);
    $id=array_key_first($report['sources']);
    trafficCheck($report['sources'][$id]===[4,4]);
    $file=$dir.'/'.(intdiv($t,3600)%168);
    $raw=file_get_contents($file);
    trafficCheck(!str_contains($raw,'192.0.2.1') && !str_contains($raw,'never-store'));
    $lock=fopen($file.'.lock','c');
    flock($lock,LOCK_EX);
    bc_record($dir,$t,'stations.php',$server,200);
    fclose($lock);
    trafficCheck(bc_report($dir,$t)['hour']===4);
    bc_record($dir,$t+60,'station-usage.php',$server,200);
    $next=bc_report($dir,$t+60);
    trafficCheck($next['days']===['2026-12-29'=>1,'2026-12-28'=>4] && !isset($next['sources'][$id]));
    trafficCheck(bc_report($dir,$t+169*3600)['days']===[]);
    $allowed=true;
    $page='security';
    ob_start();
    require __DIR__.'/../public/root-security.php';
    trafficCheck(str_contains(ob_get_clean(),'Безопасность API'));
} finally {
    foreach (glob($dir.'/*') as $file) unlink($file);
    rmdir($dir);
}
passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/admin-security-route.php'), $exitCode);
trafficCheck($exitCode===0);
echo "Traffic checks passed\n";
