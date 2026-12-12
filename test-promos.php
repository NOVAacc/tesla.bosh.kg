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
    $wa = 'https://wa.me/996555123456';
    check_promo(promo_link('+996 (555) 12-34-56') === $wa);
    check_promo(promo_link('wa.me/+996555123456') === $wa);
    check_promo(promo_link('https://wa.me/996555123456?text=Привет мир') === $wa.'?text='.rawurlencode('Привет мир'));
    check_promo(promo_link($wa.'?text=Hi%20there') === $wa.'?text=Hi%20there');
    check_promo(promo_link('whatsapp://send?phone=+996555123456&text=Hi') === 'https://api.whatsapp.com/send?phone=996555123456&text=Hi');
    check_promo(promo_link('wa.me/message/ABC123') === 'https://wa.me/message/ABC123');
    foreach (['javascript:alert(1)','http://example.com','wa.me/123','https://wa.me@invalid.example'] as $invalid) {
        try { promo_link($invalid); throw new RuntimeException('Invalid link accepted'); }
        catch (InvalidArgumentException $expected) {}
    }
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
    $adPost = ['operation'=>'save','id'=>$one,'title'=>'Timed','mode'=>'expand','body'=>'Details','days'=>'2','active'=>'on'];
    promo_save($adPost,100);
    check_promo(!isset(promo_read()['items'][$one]['expiresAt']));
    promo_save(['operation'=>'settings','enabled'=>'on','seconds'=>'10'],200);
    $end = 200 + 2*86400;
    promo_save(['operation'=>'pause','id'=>$one],300);
    promo_save(['operation'=>'resume','id'=>$one],400);
    promo_save($adPost,500);
    $timed = promo_read()['items'][$one];
    check_promo($timed['expiresAt'] === $end && !promo_expired($timed,$end-1) && promo_expired($timed,$end));
    try {
        promo_save(['operation'=>'resume','id'=>$one],$end);
        throw new RuntimeException('Expired ad resumed');
    } catch (InvalidArgumentException $expected) {}
    promo_save($adPost + ['restart'=>'on'],$end+1);
    check_promo(promo_read()['items'][$one]['expiresAt'] === $end+1+2*86400);
    promo_save(['days'=>''] + $adPost,$end+2);
    check_promo(!isset(promo_read()['items'][$one]['expiresAt']));
    foreach (['-1','0','2.5','10000'] as $bad) {
        try {
            promo_save(['days'=>$bad] + $adPost,$end+3);
            throw new RuntimeException('Invalid duration accepted');
        } catch (InvalidArgumentException $expected) {}
    }
    check_promo(str_contains($html,'multipart/form-data') && str_contains($html,'name="banner"'));
    $imagePost = ['format'=>'image'] + $adPost;
    try {
        promo_save($imagePost);
        throw new RuntimeException('Image required');
    } catch (InvalidArgumentException $expected) {}
    $key = bin2hex(random_bytes(16));
    $file = promo_image_path($key);
    file_put_contents($file,'<svg></svg>');
    try {
        promo_image_type($file);
        throw new RuntimeException('Unsupported format accepted');
    } catch (InvalidArgumentException $expected) {}
    file_put_contents($file,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR6kAAAAASUVORK5CYII='));
    check_promo(promo_image_type($file) === 'image/png');
    $saved = promo_read();
    $saved['items'][$one]['format'] = 'image';
    $saved['items'][$one]['image'] = $key;
    file_put_contents(promo_path(),json_encode($saved,JSON_THROW_ON_ERROR));
    promo_save($imagePost);
    check_promo(promo_read()['items'][$one]['image'] === $key && is_file($file));
    promo_save(['format'=>'text'] + $adPost);
    check_promo(!isset(promo_read()['items'][$one]['image']) && !is_file($file));
} finally {
    if (isset($file) && is_file($file)) unlink($file);
    foreach ([promo_path(),promo_path().'.lock'] as $file) if (is_file($file)) unlink($file);
    rmdir($dir);
}
