<?php
declare(strict_types=1);
require __DIR__.'/../public/api/order-storage.php';
function check(bool $condition,string $label):void{if(!$condition)throw new RuntimeException($label);echo "OK: $label\n";}
function rejected(callable $fn,string $label):void{try{$fn();}catch(InvalidArgumentException $e){echo "OK: $label\n";return;}throw new RuntimeException('Expected validation: '.$label);}
$dir=sys_get_temp_dir().'/shop-test-'.bin2hex(random_bytes(8));mkdir($dir,0700);putenv('EV_PRIVATE_ENV='.$dir.'/config');
$id=str_repeat('a',32);$second=str_repeat('b',32);$catalog=[$id=>['id'=>$id,'name'=>'Коврики','price'=>'123.45','stock'=>'available','published'=>true],$second=>['id'=>$second,'name'=>'Чехол','price'=>'','stock'=>'order','published'=>true,'delivery_time'=>'14 дней']];
try{
 file_put_contents(shop_path(),json_encode($catalog,JSON_THROW_ON_ERROR));
 $fixture=[['model'=>'3','vin_suffix'=>'1234','display_name'=>'Test Tesla','battery_level'=>90],['model'=>'Y','vin_suffix'=>'5678','display_name'=>'Test Tesla Y']];
 $teslas=order_tesla_options(1,$fixture);
 check(count($teslas)===2&&$teslas[0]['label']==='Tesla Model 3 · ••••1234 (Tesla API)','Connected Tesla checkout choices');
 check(!isset($teslas[0]['battery_level'])&&!isset($teslas[0]['display_name']),'Only necessary vehicle identity exposed');
 check(order_tesla_label($teslas,$teslas[0]['id'])===$teslas[0]['label'],'Tesla choice resolved on server');
 $other=order_tesla_options(2,$fixture);
 rejected(fn()=>order_tesla_label($teslas,$other[0]['id']),'Vehicle choice scoped to account');
 check(order_tesla_options(1,[['model'=>'3','vin_suffix'=>'']])===[],'Invalid cached record skipped');
 check(shop_contact_normalize('+996 555 123 456')==='+996555123456','Seller phone normalized');
 rejected(fn()=>shop_contact_normalize('hello'),'Invalid seller phone rejected');
 shop_contact_save('+996 555 123 456');check(shop_contact_read()==='+996555123456','Seller contact stored');shop_contact_save('');check(shop_contact_read()==='','Seller contact hidden when empty');
 check(order_money('123.45')===12345,'Exact decimal conversion');
 check(order_money('')===null,'Unknown price');
 rejected(fn()=>order_money('-1'),'Negative amount rejected');
 $lines=order_lines([['id'=>$id,'qty'=>2]],$catalog);check($lines['total']===24690,'Server price and quantity calculation');
 check(order_lines([['id'=>$second,'qty'=>1]],$catalog)['total']===null,'Unknown price handled');
 rejected(fn()=>order_lines([['id'=>$id,'qty'=>0]],$catalog),'Quantity boundary');
 rejected(fn()=>order_lines([['id'=>$id,'qty'=>1],['id'=>$id,'qty'=>2]],$catalog),'Duplicate items rejected');
 $draft=$catalog;$draft[$id]['published']=false;rejected(fn()=>order_lines([['id'=>$id,'qty'=>1]],$draft),'Draft products unavailable');
 $sold=$catalog;$sold[$id]['stock']='unavailable';rejected(fn()=>order_lines([['id'=>$id,'qty'=>1]],$sold),'Unavailable product rejected');
 $data=['request_id'=>str_repeat('c',32),'phone'=>'+996 555 123 456','method'=>'pickup','items'=>[['id'=>$id,'qty'=>2]],'comment'=>''];
 $events=[];$notify=function($row,$event)use(&$events){$events[]=$event;};
 $user=['id'=>1,'email'=>'customer@example.invalid'];$row=order_create($data,$user,'Model 3',$notify);$again=order_create($data,$user,'Model 3',$notify);
 check(count($events)===1,'Notification once for new order');
 check(order_unread_count(order_read(),1)===0,'New purchase is already known to buyer');
 $qrRow=$row;$qrRow['payment_qr']='fixture';$qrRow['status']='awaiting_payment';
 check(order_qr_allowed($qrRow,1)&&!order_qr_allowed($qrRow,2)&&order_qr_allowed($qrRow,2,true),'QR access restricted to customer and admin');
 check(!isset(order_customer($qrRow)['payment_qr'])&&order_customer($qrRow)['has_payment_qr'],'QR data excluded from order response');
 check(!str_contains(order_notification($row,'New'),'customer@example.invalid'),'Notification omits customer email');
 check($row['id']===$again['id']&&count(order_read())===1,'Idempotent creation');
 check(count(order_owned(order_read(),1))===1&&count(order_owned(order_read(),2))===0,'Customer isolation');
 check(!isset(order_customer($row)['user_id']),'Private metadata omitted');
 $form=['id'=>$row['id'],'status'=>'paid','quoted_total'=>'246.90','admin_note'=>'','payment_note'=>'','eta'=>''];
 rejected(fn()=>order_update($form),'Invalid status transition');
 $form['status']='confirmed';order_update($form,[],$notify);check(count($events)===2,'Status notification');
 check(order_unread_count(order_read(),1)===1&&order_unread_count(order_read(),2)===0,'Unread status scoped to customer');
 $revision=order_revision(order_read()[$row['id']]);
 order_mark_seen(2,[['id'=>$row['id'],'revision'=>$revision]]);check(order_unread_count(order_read(),1)===1,'Other account cannot mark order read');
 order_mark_seen(1,[['id'=>$row['id'],'revision'=>$revision]]);check(order_unread_count(order_read(),1)===0,'Seen status cleared');order_update($form,[],$notify);check(count($events)===2,'No notification on unchanged save');
 $form['status']='awaiting_payment';rejected(fn()=>order_update($form),'Payment requires instructions');
 $form['payment_note']='Manual payment';order_update($form);
 order_mark_seen(1,[['id'=>$row['id'],'revision'=>$revision]]);check(order_unread_count(order_read(),1)===1,'Earlier revision cannot clear a newer update');$form['status']='paid';order_update($form);
 $form['quoted_total']='300';rejected(fn()=>order_update($form),'Paid amount immutable');
 $form['quoted_total']='246.90';$form['status']='ready';order_update($form);$form['status']='completed';order_update($form);
 check(order_read()[$row['id']]['status']==='completed','Order lifecycle');
 echo "All shop order checks passed.\n";
}finally{foreach(glob($dir.'/{*,.*}',GLOB_BRACE)?:[] as $file)if(is_file($file))unlink($file);rmdir($dir);}
