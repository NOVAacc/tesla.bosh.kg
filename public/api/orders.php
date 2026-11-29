<?php
declare(strict_types=1);
require_once __DIR__.'/account-bootstrap.php';
require_once __DIR__.'/order-storage.php';
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true))ev_response(405,['error'=>'method_not_allowed']);
try{
 ev_session();$user=ev_require_user();
 if(empty($user['email_verified_at']))ev_response(403,['error'=>'verification_required','message'=>'Подтвердите почту.']);
 $action=$_GET['action']??'';
 if($method==='GET'){
  if($action==='unread')ev_response(200,['unread'=>order_unread_count(order_read(),(int)$user['id'])]);
  if($action==='checkout')ev_response(200,['csrf'=>$_SESSION['csrf'],'tesla_vehicles'=>order_tesla_vehicles((int)$user['id']),'unread'=>order_unread_count(order_read(),(int)$user['id'])]);
  $rows=order_owned(order_read(),(int)$user['id']);usort($rows,static fn($a,$b)=>(int)order_unread($b)<=>(int)order_unread($a)?:$b['created_at']<=>$a['created_at']);
  ev_response(200,['items'=>array_map('order_customer',array_slice($rows,0,100)),'statuses'=>ORDER_STATUS,'seller_phone'=>shop_contact_read(),'csrf'=>$_SESSION['csrf']]);
 }
 $data=ev_input();ev_csrf($data);
 if($action==='seen'){
  if(!is_array($data['items']??null))throw new InvalidArgumentException('Некорректный список заказов.');
  ev_response(200,order_mark_seen((int)$user['id'],$data['items']));
 }
 $vehicleId=$data['vehicle_id']??null;$teslaId=$data['tesla_vehicle_id']??null;$vehicle='';
 if($vehicleId!==null&&$teslaId!==null)throw new InvalidArgumentException('Выберите один автомобиль.');
 if($teslaId!==null){
  $vehicle=order_tesla_label(order_tesla_vehicles((int)$user['id']),$teslaId);
 }elseif($vehicleId!==null){
  if(!is_int($vehicleId)||$vehicleId<1)throw new InvalidArgumentException('Некорректный автомобиль.');
  $query=ev_db()->prepare('SELECT make,model,model_year FROM user_vehicles WHERE id=? AND user_id=?');$query->execute([$vehicleId,$user['id']]);$car=$query->fetch();
  if(!$car)throw new InvalidArgumentException('Автомобиль не найден.');
  $vehicle=trim($car['make'].' '.$car['model'].' '.($car['model_year']??''));
 }else{$vehicle=shop_text($data,'vehicle',100);}
 $row=order_create($data,$user,$vehicle,'order_notify');
 ev_response(201,['order'=>order_customer($row)]);
}catch(InvalidArgumentException $e){ev_response(422,['error'=>'invalid_order','message'=>$e->getMessage()]);}catch(Throwable $e){error_log('Shop orders: '.$e->getMessage());ev_response(503,['error'=>'service_unavailable','message'=>'Не удалось обработать заказ. Попробуйте позже.']);}
