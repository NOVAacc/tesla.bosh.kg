<?php
declare(strict_types=1);
require_once __DIR__.'/shop-storage.php';
require_once __DIR__.'/root-access.php';
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header("Content-Security-Policy: default-src 'none'; sandbox");
if(!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)){http_response_code(405);exit;}
$product=$_GET['product']??null;$photo=$_GET['photo']??null;
if(!shop_photo_valid($product)||!shop_photo_valid($photo)){http_response_code(404);exit;}
try{
 $item=shop_read()[$product]??null;
 if(!$item||!in_array($photo,shop_photo_ids($item),true)){http_response_code(404);exit;}
 if(empty($item['published'])){
  if(($_GET['admin']??'')!=='1'){http_response_code(404);exit;}
  ev_session();$allowed=ev_root_access(ev_user());session_write_close();
  if(!$allowed){http_response_code(404);exit;}
 }
 $file=shop_photo_path($photo);
 $handle=@fopen($file,'rb');
 if(!$handle){http_response_code(404);exit;}
 $stat=fstat($handle);
 header('Content-Type: image/jpeg');
 header('Content-Disposition: inline; filename="product.jpg"');
 header('Content-Length: '.(int)$stat['size']);
 if(($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD')fpassthru($handle);
 fclose($handle);
}catch(Throwable $e){error_log('Shop photo: '.$e->getMessage());http_response_code(503);}
