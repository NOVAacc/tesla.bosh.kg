<?php
declare(strict_types=1);
require_once __DIR__.'/account-bootstrap.php';
require_once __DIR__.'/shop-storage.php';
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') ev_response(405,['error'=>'method_not_allowed']);
try {
  ev_response(200,['seller_phone'=>shop_contact_read(),'generations'=>SHOP_GENERATIONS,'categories'=>SHOP_CATEGORIES,'options'=>SHOP_OPTIONS,'items'=>array_values(array_map(static function($i){
    unset($i['image']);
    $i['photos']=array_map(static fn($photo)=>shop_photo_url($i['id'],$photo),shop_photo_ids($i));
    return $i;
  },array_filter(shop_read(),static fn($i)=>!empty($i['published']))))]);
} catch(Throwable $e) { error_log('Shop catalog: '.$e->getMessage());ev_response(503,['error'=>'service_unavailable']); }
