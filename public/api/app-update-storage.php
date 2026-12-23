<?php
declare(strict_types=1);
function app_update_path(): string {
  return dirname(getenv('EV_PRIVATE_ENV') ?: '/home/g143326/.tesla-ev.env').'/.bosh-app-updates.json';
}
function app_update_defaults(): array {
  return ['enabled'=>false,'version'=>'','minimum_version'=>'','mode'=>'optional','url'=>'','title'=>'Доступно обновление','message'=>'Обновите Bosh Charge до последней версии.'];
}
function app_update_read(): array {
  $path=app_update_path(); $defaults=['ios'=>app_update_defaults(),'android'=>app_update_defaults(),
    'apk'=>app_update_defaults()+['versionCode'=>0,'message_ky'=>'']];
  if (!is_file($path)) return $defaults;
  $data=json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
  foreach ($defaults as $os=>$default) $defaults[$os]=array_replace($default,$data[$os]??[]);
  return $defaults;
}
function app_update_version_valid(string $v): bool {
  return preg_match('/\A[0-9]{1,6}(?:\.[0-9]{1,6}){0,2}\z/D',$v)===1;
}
function app_update_url_valid(string $os,string $url): bool {
  if ($os==='apk') return preg_match('~\Ahttps://charge\.bosh\.kg/BoshCharge[-A-Za-z0-9_.()]*\.apk\z~D',$url)===1;
  $p=parse_url($url);
  if (!$p || ($p['scheme']??'')!=='https' || isset($p['user']) || isset($p['pass']) || isset($p['port'])) return false;
  return $os==='ios'
    ? ($p['host']??'')==='apps.apple.com' && preg_match('~/id[0-9]+/?$~',$p['path']??'')===1
    : ($p['host']??'')==='play.google.com' && ($p['path']??'')==='/store/apps/details' && preg_match('/(?:^|&)id=kg\.bosh\.tesla(?:&|$)/',$p['query']??'')===1;
}
function app_update_save(array $form): void {
  $settings=[];
  foreach (['ios','android','apk'] as $os) {
    if ($os==='apk' && !isset($form[$os])) {
      $settings[$os]=app_update_read()[$os];
      continue;
    }
    $item=app_update_defaults();$item['enabled']=isset($form[$os]['enabled']);
    foreach (['minimum_version'=>24,'version'=>24,'url'=>500,'title'=>80,'message'=>500] as $key=>$limit) {
      $value=$form[$os][$key]??'';
      if (!is_string($value)||!mb_check_encoding($value,'UTF-8')||mb_strlen($value)>$limit) throw new InvalidArgumentException('Проверьте длину полей.');
      $item[$key]=trim($value);
    }
    if (($item['enabled']||$item['version']!=='')&&!app_update_version_valid($item['version'])) throw new InvalidArgumentException('Укажите версию в формате 1.2.3.');
    if ($os==='apk') {
      $code=$form[$os]['versionCode']??'';
      if ($code==='' && !$item['enabled']) $code=0;
      elseif (!is_string($code) || !preg_match('/^[1-9][0-9]{0,9}$/D',$code) || (int)$code>2100000000)
        throw new InvalidArgumentException('Укажите versionCode APK от 1 до 2100000000.');
      $item['versionCode']=(int)$code;
      $item['minimum_version']='';
      $ky=$form[$os]['message_ky']??'';
      if (!is_string($ky)||!mb_check_encoding($ky,'UTF-8')||mb_strlen($ky)>500)
        throw new InvalidArgumentException('Проверьте описание на кыргызском языке.');
      $item['message_ky']=trim($ky);
      if (($item['enabled']||$item['url']!=='')&&!app_update_url_valid($os,$item['url']))
        throw new InvalidArgumentException('Укажите HTTPS-ссылку на BoshCharge*.apk на charge.bosh.kg.');
    } else {
      $item['mode']=$form[$os]['mode']??'optional';
      if (!in_array($item['mode'],['optional','required'],true)) throw new InvalidArgumentException('Некорректный режим обновления.');
      if ($item['minimum_version']!=='' && (!app_update_version_valid($item['minimum_version']) || !app_update_version_valid($item['version']) || version_compare($item['minimum_version'],$item['version'],'>'))) throw new InvalidArgumentException('Минимальная версия не должна превышать последнюю.');
      if ($item['mode']==='required' && $item['minimum_version']==='') throw new InvalidArgumentException('Укажите минимальную версию для обязательного обновления.');
      if (($item['enabled']||$item['url']!=='')&&!app_update_url_valid($os,$item['url'])) throw new InvalidArgumentException('Укажите официальную ссылку на приложение в соответствующем магазине.');
    }
    if ($item['title']===''||$item['message']==='') throw new InvalidArgumentException('Заполните заголовок и сообщение.');
    $settings[$os]=$item;
  }
  $path=app_update_path();$temp=tempnam(dirname($path),'.app-update-');
  if ($temp===false) throw new RuntimeException('Cannot create settings file');
  try {
    $json=json_encode($settings,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    if (file_put_contents($temp,$json)!==strlen($json)||!rename($temp,$path)) throw new RuntimeException('Cannot save settings');
  } finally {if(is_file($temp)) unlink($temp);}
}
