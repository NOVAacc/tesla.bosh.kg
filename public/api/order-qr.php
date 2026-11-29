<?php
declare(strict_types=1);
require_once __DIR__.'/root-access.php';
require_once __DIR__.'/order-storage.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; sandbox");
if(!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)){http_response_code(405);exit;}
try{
 ev_session();$user=ev_user();$id=$_GET['id']??null;
 if(!$user||!shop_photo_valid($id)){http_response_code(404);exit;}
 $row=order_read()[$id]??null;
 if(!$row||!order_qr_allowed($row,(int)$user['id'],ev_root_access($user))){http_response_code(404);exit;}
 $bytes=base64_decode($row['payment_qr'],true);
 if($bytes===false){http_response_code(404);exit;}
 session_write_close();
 header('Content-Type: image/png');header('Content-Disposition: inline; filename="payment-qr.png"');header('Content-Length: '.strlen($bytes));
 if(($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD')echo $bytes;
}catch(Throwable $e){error_log('Order QR unavailable');http_response_code(503);}
