<?php
declare(strict_types=1);
const SHOP_GENERATIONS = ["3-legacy"=>"Model 3 · 2017–2020 · дорестайлинг","3-refresh"=>"Model 3 · 2021–2023 · обновление","3-highland"=>"Model 3 · 2023+ · Highland","y-legacy"=>"Model Y · 2020–2025 · дорестайлинг","y-juniper"=>"Model Y · 2025+ · Juniper","s-legacy"=>"Model S · 2012–2016 · дорестайлинг","s-refresh"=>"Model S · 2016–2021 · рестайлинг","s-palladium"=>"Model S · 2021+ · Palladium","x-legacy"=>"Model X · 2015–2021 · дорестайлинг","x-palladium"=>"Model X · 2021+ · Palladium","cybertruck"=>"Cybertruck · 2023+"];
const SHOP_CATEGORIES = [
 'charge'=>'Зарядка и адаптеры','interior'=>'Аксессуары салона','exterior'=>'Аксессуары кузова','parts'=>'Прочие запчасти',
 'mats'=>'Коврики и багажник','storage'=>'Органайзеры и хранение','screens'=>'Экраны и мультимедиа','lighting'=>'Освещение и оптика',
 'wheels'=>'Колёса, шины и диски','suspension'=>'Подвеска и рулевое управление','brakes'=>'Тормозная система','body'=>'Кузовные детали',
 'glass'=>'Стёкла и зеркала','climate'=>'Климат и фильтры','electric'=>'Электрика и электроника','battery'=>'Аккумуляторы и питание',
 'maintenance'=>'Расходники и обслуживание','care'=>'Уход и детейлинг','protection'=>'Защита и тонировка','tools'=>'Инструменты и оборудование',
 'camping'=>'Путешествия и кемпинг','merch'=>'Сувениры и мерч'
];
const SHOP_OPTIONS = ['market'=>['US','EU','CN','Other'],'trim'=>['Standard Range','Long Range','Performance','Plaid','RWD','AWD','Other'],'connector'=>['NACS','CCS2','GB/T','Type2'],'steering'=>['LHD','RHD']];
function shop_path(): string {
  return dirname(getenv('EV_PRIVATE_ENV') ?: '/home/g143326/.tesla-ev.env').'/.tesla-shop.json';
}
function shop_contact_path():string{return dirname(shop_path()).'/.tesla-shop-contact.json';}
function shop_contact_normalize($raw):string{
 if(!is_string($raw)||strlen($raw)>40)throw new InvalidArgumentException('Укажите корректный номер WhatsApp.');
 $raw=trim($raw);if($raw==='')return '';
 if(!preg_match('/^\\+?[0-9 ()-]+$/D',$raw))throw new InvalidArgumentException('Введите телефон в международном формате.');
 $digits=preg_replace('/[^0-9]/','',$raw);
 if(!preg_match('/^[1-9][0-9]{6,14}$/D',$digits))throw new InvalidArgumentException('Введите телефон с кодом страны, например +996.');
 return '+'.$digits;
}
function shop_contact_read():string{
 $path=shop_contact_path();if(!is_file($path))return '';
 $data=json_decode((string)file_get_contents($path),true);
 try{return shop_contact_normalize($data['phone']??'');}catch(InvalidArgumentException $e){return '';}
}
function shop_contact_save($phone):void{
 $phone=shop_contact_normalize($phone);$path=shop_contact_path();$tmp=tempnam(dirname($path),'.shop-contact-');
 if($tmp===false)throw new RuntimeException('Contact storage unavailable');
 try{chmod($tmp,0600);$json=json_encode(['phone'=>$phone],JSON_THROW_ON_ERROR);if(file_put_contents($tmp,$json)!==strlen($json)||!rename($tmp,$path))throw new RuntimeException('Contact save failed');}finally{if(is_file($tmp))unlink($tmp);}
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
const SHOP_PHOTO_LIMIT=1048576;
function shop_photo_dir(): string { return dirname(shop_path()).'/.tesla-shop-photos'; }
function shop_photo_valid($id): bool {return is_string($id)&&preg_match('/^[a-f0-9]{32}$/D',$id)===1;}
function shop_photo_ids(array $item): array {return array_values(array_filter((array)($item['photos']??[]),'shop_photo_valid'));}
function shop_photo_path(string $id): string {
 if(!shop_photo_valid($id)) throw new InvalidArgumentException('Некорректное фото.');
 return shop_photo_dir().'/'.$id.'.jpg';
}
function shop_photo_url(string $product,string $photo,bool $admin=false): string {
 return '/api/shop-photo.php?product='.rawurlencode($product).'&photo='.rawurlencode($photo).($admin?'&admin=1':'');
}
function shop_upload_photos(array $upload,int $remaining,array &$created): array {
 if(!$upload) return [];
 foreach(['name','tmp_name','error','size'] as $key)
  if(!isset($upload[$key])||!is_array($upload[$key])||!array_is_list($upload[$key])) throw new InvalidArgumentException('Некорректная загрузка.');
 $n=count($upload['error']);
 foreach(['name','tmp_name','size'] as $key) if(count($upload[$key])!==$n) throw new InvalidArgumentException('Некорректная загрузка.');
 if($n===1&&$upload['error'][0]===UPLOAD_ERR_NO_FILE) return [];
 if($n>$remaining||$n>5) throw new InvalidArgumentException('Не более 5 фото на товар.');
 $dir=shop_photo_dir();
 if(!is_dir($dir)&&!@mkdir($dir,0700)&&!is_dir($dir)) throw new RuntimeException('Photo directory unavailable');
 if(!function_exists('imagecreatefromjpeg')) throw new RuntimeException('JPEG decoder unavailable');
 $ids=[];
 for($i=0;$i<$n;$i++){
  $name=$upload['name'][$i];$tmp=$upload['tmp_name'][$i];$size=$upload['size'][$i];
  if($upload['error'][$i]!==UPLOAD_ERR_OK||!is_string($name)||!is_string($tmp)||!is_int($size)||$size<1||$size>SHOP_PHOTO_LIMIT||!is_uploaded_file($tmp)||filesize($tmp)!==$size||strtolower(pathinfo($name,PATHINFO_EXTENSION))!=='jpg') throw new InvalidArgumentException('Каждое фото должно быть файлом .jpg до 1 МБ.');
  $info=@getimagesize($tmp);
  if(!$info||$info[2]!==IMAGETYPE_JPEG||$info[0]<1||$info[1]<1||max($info[0],$info[1])>4096||$info[0]*$info[1]>12000000||(new finfo(FILEINFO_MIME_TYPE))->file($tmp)!=='image/jpeg') throw new InvalidArgumentException('Разрешены только JPG до 4096 пикселей и 12 Мп.');
  $img=@imagecreatefromjpeg($tmp);
  if($img===false) throw new InvalidArgumentException('Не удалось прочитать JPG.');
  $photo=bin2hex(random_bytes(16));$target=shop_photo_path($photo);$temp=tempnam($dir,'.photo-');
  if($temp===false){imagedestroy($img);throw new RuntimeException('Cannot create photo');}
  try {
   chmod($temp,0600);$ok=false;
   foreach([88,78,68,58,48,38] as $quality){
    if(!imagejpeg($img,$temp,$quality)) throw new RuntimeException('JPEG encoding failed');
    clearstatcache(true,$temp);
    if(filesize($temp)>0&&filesize($temp)<=SHOP_PHOTO_LIMIT){$ok=true;break;}
   }
   if(!$ok) throw new InvalidArgumentException('Изображение слишком сложное. Уменьшите его разрешение.');
   if(!rename($temp,$target)) throw new RuntimeException('Cannot store photo');
   $created[]=$photo;$ids[]=$photo;
  } finally {imagedestroy($img);if(is_file($temp))unlink($temp);}
 }
 return $ids;
}
function shop_save(array $form,array $upload=[]): void {
  $id=shop_text($form,'id',32);
  if ($id!==''&&!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new InvalidArgumentException('Некорректный товар');
  $path=shop_path();$lock=fopen($path.'.lock','c');
  if (!$lock) throw new RuntimeException('Catalog lock unavailable');
  chmod($path.'.lock',0600);
  $created=[];$removed=[];$committed=false;
  try {
    if (!flock($lock,LOCK_EX)) throw new RuntimeException('Catalog lock failed');
    $items=shop_read();
    if ($id!==''&&!isset($items[$id])) throw new InvalidArgumentException('Товар не найден');
    if (($form['action']??'')==='archive') {
      if ($id==='') throw new InvalidArgumentException('Товар не найден');
      $items[$id]['published']=false;
    } else {
      $item=[];
      foreach(['name'=>150,'description'=>2000,'notes'=>1000,'price'=>12,'category'=>20,'stock'=>20,'delivery_time'=>120,'from'=>7,'to'=>7] as $key=>$max) $item[$key]=shop_text($form,$key,$max);
      if ($item['name']===''||!isset(SHOP_CATEGORIES[$item['category']])||!in_array($item['stock'],['available','order','unavailable'],true)) throw new InvalidArgumentException('Укажите название, категорию и наличие.');
      if ($item['stock']==='order'&&$item['delivery_time']==='') throw new InvalidArgumentException('Укажите ориентировочный срок доставки для товара под заказ.');
      if ($item['stock']!=='order') $item['delivery_time']='';
      if ($item['price']!==''&&!preg_match('/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?$/D',$item['price'])) throw new InvalidArgumentException('Некорректная цена.');
      foreach(['from','to'] as $k) if($item[$k]!==''&&!preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D',$item[$k])) throw new InvalidArgumentException('Некорректный месяц производства.');
      if($item['from']!==''&&$item['to']!==''&&$item['from']>$item['to']) throw new InvalidArgumentException('Проверьте диапазон производства.');
      $item['generations']=shop_choices($form,'generations',array_keys(SHOP_GENERATIONS));
      if (!$item['generations']) throw new InvalidArgumentException('Выберите хотя бы одно поколение.');
      foreach(SHOP_OPTIONS as $k=>$options) $item[$k]=shop_choices($form,$k,$options);
      $item['published']=isset($form['published']);
      $id=$id?:bin2hex(random_bytes(16));$item['id']=$id;
      $old=$items[$id]??[];
      $existing=shop_photo_ids($old);
      $removed=shop_choices($form,'remove_photos',$existing);
      $kept=array_values(array_diff($existing,$removed));
      $item['photos']=array_merge($kept,shop_upload_photos($upload,5-count($kept),$created));
      // Preserve legacy URL in storage only; new public catalog never embeds it.
      if(isset($old['image'])) $item['image']=$old['image'];
      $items[$id]=$item;
    }
    $tmp=tempnam(dirname($path),'.shop-');
    if($tmp===false) throw new RuntimeException('Cannot create catalog file');
    try {
      chmod($tmp,0600);
      $json=json_encode($items,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
      if(file_put_contents($tmp,$json)!==strlen($json)||!rename($tmp,$path)) throw new RuntimeException('Cannot save catalog');
    } finally {if(is_file($tmp)) unlink($tmp);}
    $committed=true;
  } finally {
    foreach($committed?$removed:$created as $photo) { $file=shop_photo_path($photo);if(is_file($file)) @unlink($file); }
    flock($lock,LOCK_UN);fclose($lock);
  }
}
