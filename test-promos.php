<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/public/api/map-promos.php';
$dir = sys_get_temp_dir().'/promo-test-'.bin2hex(random_bytes(8));
if (!mkdir($dir,0700) || !putenv('EV_PRIVATE_ENV='.$dir.'/config')) throw new RuntimeException();
function check_promo(bool $ok): void {
    if (!$ok) throw new RuntimeException('Unexpected promotion state');
}
try {
    check_promo(!promo_read()['enabled']);
    promo_save(['operation'=>'save','mode'=>'expand','title'=>'<Test>','body'=>'Details','active'=>'on']);
    promo_save(['operation'=>'save','mode'=>'link','title'=>'Second','url'=>'https://example.com','active'=>'on']);
    [$one,$two] = array_keys(promo_read()['items']);
    promo_save(['operation'=>'first','id'=>$two]);
    promo_save(['operation'=>'pause','id'=>$one]);
    promo_save(['operation'=>'settings','enabled'=>'on','seconds'=>'15']);
    $promos = promo_read();
    check_promo(array_key_first($promos['items']) === $two && !$promos['items'][$one]['active']);
    check_promo($promos['enabled'] && $promos['seconds'] === 15);
    $allowed = true;
    $csrf = 'test';
    $promoDone = $promoError = '';
    $_GET['edit'] = $one;
    ob_start();
    require __DIR__.'/public/root-promos.php';
    $html = ob_get_clean();
    check_promo(str_contains($html,'id="promoPreview"') && str_contains($html,'&lt;Test&gt;') && !str_contains($html,'<Test>'));
    promo_save(['operation'=>'resume','id'=>$one]);
    promo_save(['operation'=>'stop']);
    check_promo(!promo_read()['enabled'] && promo_read()['items'][$one]['active'] && promo_read()['seconds']===15);
    promo_save(['operation'=>'delete','id'=>$two]);
    check_promo(count(promo_read()['items'])===1);
} finally {
    foreach ([promo_path(),promo_path().'.lock'] as $file) if (is_file($file)) unlink($file);
    rmdir($dir);
}
