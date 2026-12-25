<?php
declare(strict_types=1);
require_once __DIR__.'/../public/api/share-storage.php';

(function (): void {
    $dir = sys_get_temp_dir().'/bosh-share-'.bin2hex(random_bytes(8));
    if (!mkdir($dir,0700)) throw new RuntimeException('test directory');
    $original = getenv('EV_PRIVATE_ENV');
    putenv('EV_PRIVATE_ENV='.$dir.'/.env');
    try {
        if (share_read() !== share_defaults()) throw new RuntimeException('defaults');
        $data = share_defaults();
        $data['message'] = "Привет!\nКарта";
        $data['ios'] = 'https://apps.apple.com/kg/app/bosh-charge/id6842093463';
        share_save($data);
        if (share_read() != $data) throw new RuntimeException('round trip');
        foreach (['ios'=>'javascript:alert(1)','url'=>'http://example.org','android'=>'https://user:pass@example.org','style'=>'red','label'=>str_repeat('я',21),'icon'=>[], 'message'=>' '] as $key=>$value) {
            try {
                share_save([$key=>$value]+$data);
                throw new RuntimeException('accepted invalid '.$key);
            } catch (InvalidArgumentException $e) {}
        }
        if (share_read() != $data) throw new RuntimeException('rejected form changed storage');
    } finally {
        if (is_file(share_path())) unlink(share_path());
        rmdir($dir);
        putenv($original === false ? 'EV_PRIVATE_ENV' : 'EV_PRIVATE_ENV='.$original);
    }
})();
