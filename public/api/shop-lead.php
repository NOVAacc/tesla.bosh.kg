<?php
declare(strict_types=1);
require_once __DIR__.'/account-bootstrap.php';
require_once __DIR__.'/order-storage.php';
header('Referrer-Policy: no-referrer');header('X-Frame-Options: DENY');
try{
 $method=$_SERVER['REQUEST_METHOD']??'GET';
 if(!in_array($method,['GET','POST'],true))ev_response(405,['error'=>'method_not_allowed']);
 ev_session();
 if(!isset($_SESSION['shop_visitor']))$_SESSION['shop_visitor']=bin2hex(random_bytes(16));
 if($method==='GET')ev_response(200,['csrf'=>$_SESSION['csrf']]);
 $data=ev_input();ev_csrf($data);
 $visitor=$_SESSION['shop_visitor'];$uid=0;
 if(isset($_SESSION['uid'])){$user=ev_user();$uid=(int)($user['id']??0);}
 session_write_close();
 $ipHash=hash('sha256',(string)($_SERVER['REMOTE_ADDR']??'unknown'));
 ev_response(201,order_whatsapp_lead($data,$uid,$visitor,$ipHash,'order_notify'));
}catch(InvalidArgumentException $e){ev_response(422,['error'=>'invalid_lead','message'=>$e->getMessage()]);}catch(Throwable $e){error_log('WhatsApp order lead: '.$e->getMessage());ev_response(503,['error'=>'service_unavailable','message'=>'Не удалось зарегистрировать заявку. Попробуйте ещё раз.']);}
