<?php
declare(strict_types=1);
require_once __DIR__.'/api/root-access.php';
require_once __DIR__.'/api/shop-storage.php';
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
ev_session();
if (!ev_root_access(ev_user())) {http_response_code(403);exit('Доступ запрещён');}
$error='';$rows=[];
try {
  if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
    ev_csrf($_POST);shop_save($_POST);header('Location: /root/shop?saved=1',true,303);exit;
  }
} catch(InvalidArgumentException $e){$error=$e->getMessage();} catch(Throwable $e){error_log('Shop save: '.$e->getMessage());$error='Не удалось сохранить товар.';}
try{$rows=shop_read();}catch(Throwable $e){error_log('Shop read: '.$e->getMessage());$error='Не удалось загрузить каталог.';}
$edit=is_string($_GET['edit']??null)?($_GET['edit']):'';
$item=$rows[$edit]??[];
if($error!==''&&($_SERVER['REQUEST_METHOD']??'GET')==='POST')$item=$_POST;
$csrf=$_SESSION['csrf'];session_write_close();
function sh($v):string{return htmlspecialchars(is_scalar($v)?(string)$v:'',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function shop_selected($key,$value,$item):string{return ($item[$key]??'')===$value?' selected':'';}
?><!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Магазин · Админка</title><link rel="stylesheet" href="/root.css"><link rel="stylesheet" href="/root-shop.css"></head><body><main>
<nav><a href="/root">← Админка</a><a href="/shop">Открыть магазин</a></nav><h1>TESLA.BOSH Магазин</h1>
<?php if($error):?><p role="alert"><?=sh($error)?></p><?php elseif(isset($_GET['saved'])):?><p role="status">Изменения сохранены.</p><?php endif;?>
<section class="card"><h2><?=empty($item['id'])?'Новый товар':'Редактирование товара'?></h2>
<form method="post" action="/root/shop" class="shop-admin-form">
<input type="hidden" name="csrf" value="<?=sh($csrf)?>"><input type="hidden" name="id" value="<?=sh($item['id']??'')?>">
<label>Название<input name="name" maxlength="150" required value="<?=sh($item['name']??'')?>"></label>
<label>Категория<select name="category"><?php foreach(SHOP_CATEGORIES as $k=>$v):?><option value="<?=sh($k)?>"<?=shop_selected('category',$k,$item)?>><?=sh($v)?></option><?php endforeach;?></select></label>
<label>Описание<textarea name="description" maxlength="2000" rows="4"><?=sh($item['description']??'')?></textarea></label>
<label>Цена, сом (пусто — уточняется)<input name="price" type="number" min="0" max="99999999" step=".01" value="<?=sh($item['price']??'')?>"></label>
<label>Наличие<select name="stock"><?php foreach(['available'=>'В наличии','order'=>'Под заказ','unavailable'=>'Нет в наличии'] as $k=>$v):?><option value="<?=sh($k)?>"<?=shop_selected('stock',$k,$item)?>><?=sh($v)?></option><?php endforeach;?></select></label>
<label>HTTPS-ссылка на фото<input type="url" name="image" maxlength="1000" value="<?=sh($item['image']??'')?>"></label>
<fieldset><legend>Поколения Tesla (можно несколько)</legend><p class="note">Годы ориентировочные, учитывайте рынок и фактический месяц выпуска.</p><div class="shop-checks"><?php foreach(SHOP_GENERATIONS as $k=>$v):?><label><input type="checkbox" name="generations[]" value="<?=sh($k)?>"<?=in_array($k,(array)($item['generations']??[]),true)?' checked':''?>><?=sh($v)?></label><?php endforeach;?></div></fieldset>
<div class="shop-checks"><label>Производство с<input type="month" name="from" value="<?=sh($item['from']??'')?>"></label><label>Производство по<input type="month" name="to" value="<?=sh($item['to']??'')?>"></label></div>
<?php foreach(['market'=>'Рынок','trim'=>'Комплектация','connector'=>'Разъём','steering'=>'Руль'] as $key=>$title):?><fieldset><legend><?=sh($title)?> (пусто — без ограничения)</legend><div class="shop-checks"><?php foreach(SHOP_OPTIONS[$key] as $v):?><label><input type="checkbox" name="<?=sh($key)?>[]" value="<?=sh($v)?>"<?=in_array($v,(array)($item[$key]??[]),true)?' checked':''?>><?=sh($v)?></label><?php endforeach;?></div></fieldset><?php endforeach;?>
<label>Исключения и пояснения совместимости<textarea name="notes" maxlength="1000" rows="3"><?=sh($item['notes']??'')?></textarea></label>
<label class="shop-published"><input type="checkbox" name="published" <?=!empty($item['published'])?'checked':''?>>Опубликовать</label>
<button type="submit">Сохранить товар</button> <a href="/root/shop">Очистить форму</a>
</form></section>
<section class="card"><h2>Товары (<?=count($rows)?>)</h2><?php if(!$rows):?><p>Пока товаров нет.</p><?php endif;?>
<?php foreach(array_reverse($rows,true) as $id=>$row):?><article class="shop-admin-row"><div><strong><?=sh($row['name'])?></strong><p><?=!empty($row['published'])?'Опубликован':'Черновик'?> · <?=sh($row['price']?:'Цена уточняется')?> </p></div><a href="/root/shop?edit=<?=sh($id)?>">Редактировать</a><?php if(!empty($row['published'])):?><form method="post" action="/root/shop"><input type="hidden" name="csrf" value="<?=sh($csrf)?>"><input type="hidden" name="id" value="<?=sh($id)?>"><button name="action" value="archive">Скрыть</button></form><?php endif;?></article><?php endforeach;?></section></main></body></html>