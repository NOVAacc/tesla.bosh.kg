<?php
declare(strict_types=1);
const SHOP_GENERATIONS = ["3-legacy"=>"Model 3 · 2017–2020 · дорестайлинг","3-refresh"=>"Model 3 · 2021–2023 · обновление","3-highland"=>"Model 3 · 2023+ · Highland","y-legacy"=>"Model Y · 2020–2025 · дорестайлинг","y-juniper"=>"Model Y · 2025+ · Juniper","s-legacy"=>"Model S · 2012–2016 · дорестайлинг","s-refresh"=>"Model S · 2016–2021 · рестайлинг","s-palladium"=>"Model S · 2021+ · Palladium","x-legacy"=>"Model X · 2015–2021 · дорестайлинг","x-palladium"=>"Model X · 2021+ · Palladium","cybertruck"=>"Cybertruck · 2023+"];
const SHOP_CATEGORIES = ['charge'=>'Зарядка','interior'=>'Салон','exterior'=>'Кузов','parts'=>'Запчасти'];
const SHOP_OPTIONS = ['market'=>['US','EU','CN','Other'],'trim'=>['Standard Range','Long Range','Performance','Plaid','RWD','AWD','Other'],'connector'=>['NACS','CCS2','GB/T','Type2'],'steering'=>['LHD','RHD']];
function shop_path(): string {
  return dirname(getenv('EV_PRIVATE_ENV') ?: '/home/g143326/.tesla-ev.env').'/.tesla-shop.json';
}
function shop_read(): array {
  $path=shop_path();
  return is_file($path) ? json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR) : [];
}
function shop_text(array $form,string $key,int $max): string {
  $value=$form[$key]??'';
  if (!is_string($value)||!mb_check_encoding($value,'UTF-8')||mb_strlen($value)>$max) throw new InvalidArgumentException('Проверьте поле '.$key);
  return trim($value);
}
function shop_choices(array $form,string $key,array $allowed): array {
  $values=$form[$key]??[];
  if (!is_array($values)) throw new InvalidArgumentException('Некорректный выбор');
  foreach($values as $value) if(!is_string($value)||!in_array($value,$allowed,true)) throw new InvalidArgumentException('Некорректный выбор');
  return array_values(array_unique($values));
}
function shop_save(array $form): void {
  $id=shop_text($form,'id',32);
  if ($id!==''&&!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new InvalidArgumentException('Некорректный товар');
  $path=shop_path();$lock=fopen($path.'.lock','c');
  if (!$lock) throw new RuntimeException('Catalog lock unavailable');
  chmod($path.'.lock',0600);
  try {
    if (!flock($lock,LOCK_EX)) throw new RuntimeException('Catalog lock failed');
    $items=shop_read();
    if ($id!==''&&!isset($items[$id])) throw new InvalidArgumentException('Товар не найден');
    if (($form['action']??'')==='archive') {
      if ($id==='') throw new InvalidArgumentException('Товар не найден');
      $items[$id]['published']=false;
    } else {
      $item=[];
      foreach(['name'=>150,'description'=>2000,'notes'=>1000,'price'=>12,'category'=>20,'stock'=>20,'image'=>1000,'from'=>7,'to'=>7] as $key=>$max) $item[$key]=shop_text($form,$key,$max);
      if ($item['name']===''||!isset(SHOP_CATEGORIES[$item['category']])||!in_array($item['stock'],['available','order','unavailable'],true)) throw new InvalidArgumentException('Укажите название, категорию и наличие.');
      if ($item['price']!==''&&!preg_match('/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?$/D',$item['price'])) throw new InvalidArgumentException('Некорректная цена.');
      if ($item['image']!==''&&(!filter_var($item['image'],FILTER_VALIDATE_URL)||parse_url($item['image'],PHP_URL_SCHEME)!=='https')) throw new InvalidArgumentException('Укажите HTTPS-ссылку на фото.');
      foreach(['from','to'] as $k) if($item[$k]!==''&&!preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D',$item[$k])) throw new InvalidArgumentException('Некорректный месяц производства.');
      if($item['from']!==''&&$item['to']!==''&&$item['from']>$item['to']) throw new InvalidArgumentException('Проверьте диапазон производства.');
      $item['generations']=shop_choices($form,'generations',array_keys(SHOP_GENERATIONS));
      if (!$item['generations']) throw new InvalidArgumentException('Выберите хотя бы одно поколение.');
      foreach(SHOP_OPTIONS as $k=>$options) $item[$k]=shop_choices($form,$k,$options);
      $item['published']=isset($form['published']);
      $id=$id?:bin2hex(random_bytes(16));$item['id']=$id;
      $items[$id]=$item;
    }
    $tmp=tempnam(dirname($path),'.shop-');
    if($tmp===false) throw new RuntimeException('Cannot create catalog file');
    try {
      chmod($tmp,0600);
      $json=json_encode($items,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
      if(file_put_contents($tmp,$json)!==strlen($json)||!rename($tmp,$path)) throw new RuntimeException('Cannot save catalog');
    } finally {if(is_file($tmp)) unlink($tmp);}
  } finally {flock($lock,LOCK_UN);fclose($lock);}
}
