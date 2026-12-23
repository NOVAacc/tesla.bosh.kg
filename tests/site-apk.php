<?php
declare(strict_types=1);
require __DIR__.'/../public/api/app-update-storage.php';
$dir=sys_get_temp_dir().'/bosh-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
putenv("EV_PRIVATE_ENV=$dir/config");
try {
  $form=['ios'=>app_update_defaults(),'android'=>app_update_defaults()];
  unset($form['ios']['enabled'],$form['android']['enabled']);
  app_update_save($form);
  if (app_update_read()['apk']['enabled']) throw new Exception('Enabled by default');
  $form['apk']=['enabled'=>'on','versionCode'=>'3','version'=>'2.0.1','title'=>'Обновление',
    'message'=>'Карта','message_ky'=>'Карта','mode'=>'required','url'=>'https://charge.bosh.kg/BoshCharge-3.apk'];
  app_update_save($form);
  $saved=app_update_read();
  if ($saved['apk']['versionCode']!==3 || $saved['apk']['mode']!=='optional') throw new Exception('Invalid saved release');
  foreach ([['versionCode'=>'0'],['versionCode'=>'2100000001'],['versionCode'=>'3.1'],
    ['url'=>'https://charge.bosh.kg.evil.test/BoshCharge.apk'],['url'=>'http://charge.bosh.kg/BoshCharge.apk'],
    ['url'=>'https://charge.bosh.kg/BoshCharge.apk?other']] as $bad) {
    try { app_update_save(array_replace_recursive($form,['apk'=>$bad])); throw new Exception('Accepted invalid release'); }
    catch (InvalidArgumentException $expected) {}
  }
  if (app_update_read()!==$saved) throw new Exception('Overwrote valid data');
  unset($form['apk']['enabled']);
  app_update_save($form);
  if (app_update_read()['apk']['enabled']) throw new Exception('Cannot disable');
} finally {
  if(is_file(app_update_path())) unlink(app_update_path());
  rmdir($dir);
}
