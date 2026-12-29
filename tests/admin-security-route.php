<?php
declare(strict_types=1);
// Exercise the complete admin page with isolated fixtures, never the live database.
$fixture = sys_get_temp_dir().'/bc-admin-'.bin2hex(random_bytes(8));
mkdir($fixture.'/api',0700,true);
mkdir($fixture.'/traffic',0700);
try {
    foreach (['root.php','root-security.php','root.css'] as $file) {
        copy(__DIR__.'/../public/'.$file, $fixture.'/'.$file);
    }
    $monitor = file_get_contents(__DIR__.'/../public/api/traffic-monitor.php');
    file_put_contents($fixture.'/api/traffic-monitor.php', str_replace(
        "'/home/g143326/.bosh-traffic'", "__DIR__.'/../traffic'", $monitor
    ));
    file_put_contents($fixture.'/api/root-access.php', <<<'STUB'
<?php
require_once __DIR__.'/traffic-monitor.php';
function ev_session(): void {}
function ev_user(): array { return ['id'=>1]; }
function ev_root_access($user): bool { return true; }
STUB);
    require $fixture.'/api/traffic-monitor.php';
    $time = time();
    bc_record($fixture.'/traffic',$time,'stations.php',['REMOTE_ADDR'=>'192.0.2.1'],200);
    $previous = intdiv($time,3600)-1;
    file_put_contents($fixture.'/traffic/'.($previous % BC_TRAFFIC_HOURS),
        json_encode(['hour'=>$previous,'minutes'=>'corrupt']));
    $check = bc_report($fixture.'/traffic',$time);
    if ($check['skipped'] !== 1 || $check['hour'] !== 1) throw new RuntimeException('Partial report failed');
    $_GET = ['page'=>'security'];
    ob_start();
    require $fixture.'/root.php';
    $html = ob_get_clean();
    foreach (['href="/root?page=security" aria-current="page"', 'id="securityTitle"', 'Безопасность API',
              'Статистика неполная', 'Самые активные источники', 'Запросы по дням', '</html>'] as $expected) {
        if (!str_contains($html,$expected)) throw new RuntimeException('Missing: '.$expected);
    }
    echo "Admin security route passed\n";
} finally {
    foreach (['/traffic','/api',''] as $part) {
        foreach (glob($fixture.$part.'/*') as $f) unlink($f);
        rmdir($fixture.$part);
    }
}
