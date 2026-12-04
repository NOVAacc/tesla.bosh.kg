<?php
declare(strict_types=1);
require_once __DIR__.'/shop-storage.php';
const ORDER_STATUS=['new'=>'Новая заявка','confirmed'=>'Подтверждён','awaiting_payment'=>'Ожидает оплаты','paid'=>'Оплачен','shipping'=>'В пути','ready'=>'Готов к выдаче','completed'=>'Завершён','cancelled'=>'Отменён'];
const ORDER_TRANSITIONS=['new'=>['confirmed','cancelled'],'confirmed'=>['awaiting_payment','cancelled'],'awaiting_payment'=>['paid','cancelled'],'paid'=>['shipping','ready','cancelled'],'shipping'=>['ready','cancelled'],'ready'=>['completed','cancelled'],'completed'=>[],'cancelled'=>[]];
// Checkout needs only the cached Tesla identity, not telemetry or access tokens.
function order_tesla_options(int $uid,array $vehicles):array{
 $options=[];
 foreach(array_slice($vehicles,0,3) as $car){
  if(!is_array($car))continue;
  $suffix=$car['vin_suffix']??null;
  if(!is_string($suffix)||!preg_match('/^[A-HJ-NPR-Z0-9]{4}$/D',$suffix))continue;
  $model=is_string($car['model']??null)?strtoupper($car['model']):'';
  $name=is_string($car['display_name']??null)?$car['display_name']:'';
  $title=match($model){'3','Y','S','X'=>'Tesla Model '.$model,default=>'Tesla'};
  $key=substr(hash('sha256',json_encode([$uid,$suffix,$model,$name],JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR)),0,32);
  $options[$key]=['id'=>$key,'label'=>$title.' · ••••'.$suffix.' (Tesla API)'];
 }
 return array_values($options);
}
function order_tesla_vehicles(int $uid):array{
 if($uid<1||!is_file('/home/g143326/.tesla-oauth-tokens/user-'.$uid.'.json'))return [];
 $path='/home/g143326/.tesla-vehicle-cache/user-'.$uid.'.json';
 if(!is_file($path)||!is_readable($path))return [];
 $cache=json_decode((string)file_get_contents($path),true);
 return is_array($cache['vehicles']??null)?order_tesla_options($uid,$cache['vehicles']):[];
}
function order_tesla_label(array $options,$requested):string{
 if(!shop_photo_valid($requested))throw new InvalidArgumentException('Некорректный автомобиль Tesla.');
 foreach($options as $option)if(hash_equals($option['id'],$requested))return $option['label'];
 throw new InvalidArgumentException('Подключённая Tesla больше недоступна. Обновите список автомобилей.');
}
function order_path():string{return dirname(shop_path()).'/.tesla-shop-orders.json';}
function order_read():array{$p=order_path();return is_file($p)?json_decode(file_get_contents($p),true,512,JSON_THROW_ON_ERROR):[];}
function order_atomic(callable $callback):array{
 $path=order_path();$lock=fopen($path.'.lock','c');if(!$lock)throw new RuntimeException('Orders unavailable');chmod($path.'.lock',0600);
 try{
  if(!flock($lock,LOCK_EX))throw new RuntimeException('Orders lock unavailable');
  $rows=order_read();$result=$callback($rows);
  $tmp=tempnam(dirname($path),'.orders-');if($tmp===false)throw new RuntimeException('Orders temp unavailable');
  try{chmod($tmp,0600);$json=json_encode($rows,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);if(file_put_contents($tmp,$json)!==strlen($json)||!rename($tmp,$path))throw new RuntimeException('Orders save failed');}finally{if(is_file($tmp))unlink($tmp);}
  return $result;
 }finally{flock($lock,LOCK_UN);fclose($lock);}
}
// QR images are private and re-encoded losslessly before storage.
function order_qr_upload(array $file):?string{
 if(!$file||($file['error']??null)===UPLOAD_ERR_NO_FILE)return null;
 $tmp=$file['tmp_name']??null;$size=$file['size']??null;$name=$file['name']??null;
 if(($file['error']??null)!==UPLOAD_ERR_OK||!is_string($tmp)||!is_int($size)||!is_string($name)||$size<1||$size>1048576||!is_uploaded_file($tmp)||filesize($tmp)!==$size)throw new InvalidArgumentException('QR: загрузите PNG или JPG до 1 МБ.');
 $info=@getimagesize($tmp);$mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
 $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
 if(!$info||$info[0]<1||$info[1]<1||max($info[0],$info[1])>2048||!in_array($ext,['png','jpg','jpeg'],true)||!in_array($mime,['image/png','image/jpeg'],true)||($ext==='png')!==($mime==='image/png')||($mime==='image/png'?$info[2]!==IMAGETYPE_PNG:$info[2]!==IMAGETYPE_JPEG))throw new InvalidArgumentException('QR: разрешены PNG или JPG до 2048 пикселей.');
 $img=$mime==='image/png'?@imagecreatefrompng($tmp):@imagecreatefromjpeg($tmp);
 if(!$img)throw new InvalidArgumentException('Не удалось прочитать QR.');
 ob_start();try{if(!imagepng($img,null,6))throw new RuntimeException('QR encoding failed');$bytes=ob_get_contents();}finally{ob_end_clean();imagedestroy($img);}
 if(!is_string($bytes)||$bytes===''||strlen($bytes)>4194304)throw new InvalidArgumentException('QR слишком большой.');
 return base64_encode($bytes);
}
function order_qr_allowed(array $row,int $uid,bool $admin=false):bool{
 return !empty($row['payment_qr'])&&($admin||($uid>0&&(int)$row['user_id']===$uid&&$row['status']==='awaiting_payment'));
}
function order_notification(array $row,string $event):string{
 $sum=$row['quoted_total']??$row['total'];
 return "Bosh Charge — ".$event."\nЗаказ #".substr($row['id'],0,8)."\nСтатус: ".(ORDER_STATUS[$row['status']]??'')."\nСумма: ".($sum===null?'уточняется':number_format($sum/100,2,'.',' ').' сом')."\nАдминка: https://tesla.bosh.kg/root?page=orders";
}
function order_notify(array $row,string $event):void{
 // No buyer contact or payment data in email. A failed notification must not roll back the order.
 try{
  $subject='=?UTF-8?B?'.base64_encode('Bosh Charge — '.$event).'?=';
  $headers="MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nFrom: Bosh Charge <no-reply@tesla.bosh.kg>";
  if(!@mail('gmederio@gmail.com',$subject,order_notification($row,$event),$headers))error_log('Shop order mail not accepted: '.$row['id']);
 }catch(Throwable $e){error_log('Shop order notification unavailable: '.$row['id']);}
}
function order_money(string $raw):?int{
 if($raw==='')return null;
 if(!preg_match('/^(?:0|[1-9][0-9]{0,8})(?:\.[0-9]{1,2})?$/D',$raw))throw new InvalidArgumentException('Некорректная сумма.');
 $parts=explode('.',$raw);return (int)$parts[0]*100+(int)str_pad($parts[1]??'',2,'0');
}
function order_lines(array $input,array $catalog):array{
 if(!array_is_list($input)||!count($input)||count($input)>20)throw new InvalidArgumentException('Добавьте от 1 до 20 позиций.');
 $seen=[];$lines=[];$total=0;$unknown=false;
 foreach($input as $line){
  if(!is_array($line))throw new InvalidArgumentException('Некорректный товар.');
  $id=$line['id']??null;$qty=$line['qty']??null;
  if(!shop_photo_valid($id)||isset($seen[$id])||!is_int($qty)||$qty<1||$qty>20)throw new InvalidArgumentException('Некорректное количество или товар.');
  $seen[$id]=true;$product=$catalog[$id]??null;
  if(!$product||empty($product['published'])||!in_array($product['stock'],['available','order'],true))throw new InvalidArgumentException('Один из товаров больше недоступен. Обновите корзину.');
  $price=order_money($product['price']);$subtotal=$price===null?null:$price*$qty;
  if($subtotal===null)$unknown=true;else $total+=$subtotal;
  $photos=shop_photo_ids($product);$lines[]=['id'=>$id,'photo'=>$photos?shop_photo_url($id,$photos[0]):'','name'=>$product['name'],'qty'=>$qty,'unit_price'=>$price,'subtotal'=>$subtotal,'delivery_time'=>$product['delivery_time']??'','stock'=>$product['stock']];
 }
 return ['lines'=>$lines,'total'=>$unknown?null:$total];
}
function order_create(array $data,array $user,string $vehicle,?callable $notify=null):array{
 $key=shop_text($data,'request_id',32);if(!shop_photo_valid($key))throw new InvalidArgumentException('Не удалось подготовить заказ.');
 $phone=shop_text($data,'phone',32);$digits=preg_replace('/[^0-9]/','',$phone);
 if(!preg_match('/^[+0-9 ()-]+$/D',$phone)||strlen($digits)<7||strlen($digits)>15)throw new InvalidArgumentException('Укажите корректный номер телефона.');
 $method=$data['method']??'';if(!in_array($method,['pickup','delivery'],true))throw new InvalidArgumentException('Выберите способ получения.');
 $address=shop_text($data,'address',250);if($method==='delivery'&&$address==='')throw new InvalidArgumentException('Укажите адрес доставки.');
 if($method==='pickup')$address='';
 $comment=shop_text($data,'comment',500);$items=$data['items']??null;if(!is_array($items))throw new InvalidArgumentException('Корзина пуста.');
 $created=false;
 $result=order_atomic(function(array &$rows)use($user,$key,$phone,$method,$address,$comment,$vehicle,$items,&$created){
  $uid=(int)$user['id'];$daily=0;$open=0;
  foreach($rows as $row){if((int)$row['user_id']!==$uid)continue;if($row['request_id']===$key)return $row;if($row['created_at']>=time()-86400)$daily++;if(!in_array($row['status'],['completed','cancelled'],true))$open++;}
  if($daily>=10||$open>=20)throw new InvalidArgumentException('Достигнут лимит заявок. Попробуйте позже.');
  $snapshot=order_lines($items,shop_read());$id=bin2hex(random_bytes(16));$now=time();
  $row=['id'=>$id,'request_id'=>$key,'user_id'=>$uid,'email'=>$user['email'],'phone'=>$phone,'method'=>$method,'address'=>$address,'vehicle'=>$vehicle,'comment'=>$comment,'lines'=>$snapshot['lines'],'total'=>$snapshot['total'],'quoted_total'=>null,'status'=>'new','revision'=>0,'seen_revision'=>0,'created_at'=>$now,'updated_at'=>$now,'eta'=>'','admin_note'=>'','payment_note'=>''];
  $rows[$id]=$row;$created=true;return $row;
 });
 if($created&&$notify!==null)$notify($result,'Новый заказ');
 return $result;
}
function order_revision(array $row):int{
 return isset($row['revision'])?(int)$row['revision']:(($row['status']??'new')!=='new'||($row['updated_at']??0)>($row['created_at']??0)?1:0);
}
function order_unread(array $row):bool{return order_revision($row)>(int)($row['seen_revision']??0);}
function order_unread_count(array $rows,int $uid):int{
 return count(array_filter(order_owned($rows,$uid),'order_unread'));
}
function order_mark_seen(int $uid,array $items):array{
 if(!array_is_list($items)||count($items)>100)throw new InvalidArgumentException('Некорректный список заказов.');
 foreach($items as $item)if(!is_array($item)||!shop_photo_valid($item['id']??null)||!is_int($item['revision']??null)||$item['revision']<0)throw new InvalidArgumentException('Некорректный заказ.');
 return order_atomic(function(array &$rows)use($uid,$items){
  foreach($items as $item){
   $id=$item['id'];$row=$rows[$id]??null;
   if(!$row||(int)$row['user_id']!==$uid||$item['revision']!==order_revision($row))continue;
   $row['seen_revision']=$item['revision'];$rows[$id]=$row;
  }
  return ['unread'=>order_unread_count($rows,$uid)];
 });
}
function order_owned(array $rows,int $uid):array{return array_values(array_filter($rows,static fn($r)=>(int)$r['user_id']===$uid));}
function order_update(array $form,array $upload=[],?callable $notify=null):array{
 $id=shop_text($form,'id',32);if(!shop_photo_valid($id))throw new InvalidArgumentException('Заказ не найден.');
 $status=shop_text($form,'status',25);$note=shop_text($form,'admin_note',1000);$payment=shop_text($form,'payment_note',500);$eta=shop_text($form,'eta',120);$quote=order_money(shop_text($form,'quoted_total',15));
 $newQr=order_qr_upload($upload);$remove=isset($form['remove_qr']);$event='';
 $result=order_atomic(function(array &$rows)use($id,$status,$note,$payment,$eta,$quote,$newQr,$remove,&$event){
  $row=$rows[$id]??null;if(!$row)throw new InvalidArgumentException('Заказ не найден.');
  $old=$row['status'];if(!isset(ORDER_STATUS[$status])||($status!==$old&&!in_array($status,ORDER_TRANSITIONS[$old],true)))throw new InvalidArgumentException('Недопустимый переход статуса.');
  if(in_array($old,['completed','cancelled'],true))throw new InvalidArgumentException('Заказ закрыт.');
  if(in_array($old,['paid','shipping','ready'],true)&&$quote!==$row['quoted_total'])throw new InvalidArgumentException('Оплаченную сумму нельзя изменять.');
  if(in_array($status,['awaiting_payment','paid','shipping','ready','completed'],true)&&$quote===null)throw new InvalidArgumentException('Укажите подтверждённую сумму заказа.');
  $qr=$newQr??($remove?'':($row['payment_qr']??''));
  if(in_array($old,['paid','shipping','ready'],true)&&($newQr!==null||$remove))throw new InvalidArgumentException('После оплаты QR нельзя изменить.');
  if($status==='awaiting_payment'&&$payment===''&&$qr==='')throw new InvalidArgumentException('Добавьте реквизиты, инструкции или QR оплаты.');
  if($old!==$status)$event=ORDER_STATUS[$old].' → '.ORDER_STATUS[$status];
  elseif($row['admin_note']!==$note||$row['payment_note']!==$payment||$row['eta']!==$eta||$row['quoted_total']!==$quote||($row['payment_qr']??'')!==$qr)$event='Заказ обновлён';
  if($event!=='')$row['revision']=order_revision($row)+1;
  else $row['revision']=order_revision($row);
  $row['payment_qr']=$qr;
  $row['status']=$status;$row['admin_note']=$note;$row['payment_note']=$payment;$row['eta']=$eta;$row['quoted_total']=$quote;$row['updated_at']=time();$rows[$id]=$row;return $row;
 });
 if($event!==''&&$notify!==null)$notify($result,$event);
 return $result;
}
function order_customer(array $row):array{
 $row['revision']=order_revision($row);$row['unread']=order_unread($row);unset($row['seen_revision']);
 $row['has_payment_qr']=false;unset($row['user_id'],$row['request_id'],$row['email'],$row['payment_qr'],$row['visitor'],$row['ip_hash']);
 $row['payment_note']='';$row['admin_note']='';$row['eta']='';return $row;
}

function order_whatsapp_lead(array $data,int $uid,string $visitor,string $ipHash,?callable $notify=null):array{
 $id=$data['product_id']??null;$key=$data['request_id']??null;$generation=$data['generation']??'';
 if(!shop_photo_valid($id)||!shop_photo_valid($key)||!shop_photo_valid($visitor)||!is_string($generation)||($generation!==''&&!isset(SHOP_GENERATIONS[$generation])))throw new InvalidArgumentException('Некорректная заявка.');
 $phone=shop_contact_read();if($phone==='')throw new InvalidArgumentException('Контакт продавца не указан.');
 $created=false;
 $result=order_atomic(function(array &$rows)use($id,$key,$generation,$uid,$visitor,$ipHash,&$created){
  $daily=0;$ipDaily=0;$global=0;$now=time();
  foreach($rows as $row){
   if(($row['source']??'')!=='whatsapp')continue;
   if(($row['visitor']??'')===$visitor&&$row['request_id']===$key)return $row;
   if($row['created_at']<$now-86400)continue;
   $global++;
   if(($row['visitor']??'')===$visitor||($uid>0&&(int)$row['user_id']===$uid))$daily++;
   if(($row['ip_hash']??'')===$ipHash)$ipDaily++;
  }
  if($daily>=10||$ipDaily>=30||$global>=500)throw new InvalidArgumentException('Слишком много заявок. Попробуйте позже.');
  $snapshot=order_lines([['id'=>$id,'qty'=>1]],shop_read());$orderId=bin2hex(random_bytes(16));
  $row=['id'=>$orderId,'request_id'=>$key,'user_id'=>$uid,'email'=>'','phone'=>'','method'=>'whatsapp','address'=>'','vehicle'=>$generation!==''?SHOP_GENERATIONS[$generation]:'','comment'=>'','lines'=>$snapshot['lines'],'total'=>$snapshot['total'],'quoted_total'=>null,'status'=>'new','revision'=>0,'seen_revision'=>0,'created_at'=>$now,'updated_at'=>$now,'eta'=>'','admin_note'=>'','payment_note'=>'','source'=>'whatsapp','visitor'=>$visitor,'ip_hash'=>$ipHash];
  $rows[$orderId]=$row;$created=true;return $row;
 });
 if($created&&$notify!==null)$notify($result,'Новая заявка WhatsApp');
 $line=$result['lines'][0];$price=$result['total']===null?'уточняется':number_format($result['total']/100,2,'.',' ').' сом';
 $message='Здравствуйте! Хочу заказать «'.$line['name'].'» в Bosh Charge. Цена: '.$price.'.'.($result['vehicle']!==''?' Автомобиль: '.$result['vehicle'].'.':'').' Заявка #'.substr($result['id'],0,8).'.';
 return ['id'=>$result['id'],'url'=>'https://wa.me/'.substr($phone,1).'?text='.rawurlencode($message)];
}
function order_status_only(array $form,?callable $notify=null):array{
 $id=shop_text($form,'id',32);$status=shop_text($form,'status',25);
 if(!shop_photo_valid($id)||!isset(ORDER_STATUS[$status]))throw new InvalidArgumentException('Некорректный заказ или статус.');
 $event='';
 $result=order_atomic(function(array &$rows)use($id,$status,&$event){
  $row=$rows[$id]??null;if(!$row)throw new InvalidArgumentException('Заказ не найден.');
  $old=$row['status'];
  if($old!==$status){$event=ORDER_STATUS[$old].' → '.ORDER_STATUS[$status];$row['revision']=order_revision($row)+1;$row['status']=$status;$row['updated_at']=time();$rows[$id]=$row;}
  return $row;
 });
 if($event!==''){
  require_once __DIR__.'/notifications.php';
  ev_notify_order_status($result,order_revision($result),ORDER_STATUS[$result['status']]);
  if($notify!==null)$notify($result,$event);
 }
 return $result;
}
