<?php
declare(strict_types=1);
if(!isset($allowed,$page)||!$allowed||$page!=='orders'){http_response_code(403);exit;}
function oh($v):string{return htmlspecialchars(is_scalar($v)?(string)$v:'',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function om($v):string{return $v===null?'Уточняется':number_format($v/100,2,'.',' ').' сом';}
$active=count(array_filter($orderRows,static fn($r)=>!in_array($r['status'],['completed','cancelled'],true)));
$pending=count(array_filter($orderRows,static fn($r)=>$r['status']==='new'));
$filter=is_string($_GET['status']??null)&&isset(ORDER_STATUS[$_GET['status']])?$_GET['status']:'';
$filtered=array_filter($orderRows,static fn($r)=>$filter===''||$filter===$r['status']);
$p=max(1,(int)($_GET['p']??1));$pages=max(1,(int)ceil(count($filtered)/20));$p=min($p,$pages);
?>
<div class="shop-admin"><header class="shop-admin-head"><div><span class="shop-eyebrow">TESLA.BOSH</span><h2>Заказы</h2><p>Заявки из магазина и статусы заказов.</p></div><a class="shop-secondary" href="/root?page=shop">Каталог товаров</a></header>
<div class="shop-summary"><div><span>Всего</span><strong><?=count($orderRows)?></strong></div><div><span>Новые</span><strong><?=$pending?></strong></div><div><span>Активные</span><strong><?=$active?></strong></div></div>
<?php if($orderError):?><p class="shop-notice shop-error" role="alert"><?=oh($orderError)?></p><?php elseif(isset($_GET['saved'])):?><p class="shop-notice" role="status">Заказ обновлён.</p><?php endif;?>
<nav class="order-filters" aria-label="Статусы"><a class="shop-secondary" href="/root?page=orders">Все</a><?php foreach(ORDER_STATUS as $k=>$v):?><a class="<?=$filter===$k?'shop-primary':'shop-secondary'?>" href="/root?page=orders&amp;status=<?=oh($k)?>"><?=oh($v)?></a><?php endforeach;?></nav>
<?php if(!$filtered):?><div class="card shop-empty-state"><strong>Здесь пока нет заказов</strong><p>Новые заявки появятся автоматически.</p></div><?php endif;?>
<?php foreach(array_slice($filtered,($p-1)*20,20) as $r):$closed=in_array($r['status'],['completed','cancelled'],true);?>
<details class="card order-admin-card" <?=($r['status']==='new'?'open':'')?>><summary><span><strong>Заказ #<?=oh(substr($r['id'],0,8))?></strong><small><?=oh(gmdate('d.m.Y H:i',$r['created_at']+21600))?> · Бишкек</small></span><span class="shop-badge <?=$r['status']==='new'?'is-live':''?>"><?=oh(ORDER_STATUS[$r['status']])?></span><strong><?=oh(om($r['quoted_total']??$r['total']))?></strong></summary>
<div class="order-admin-body"><div class="shop-fields"><?php if(($r['source']??'')==='whatsapp'):?><div><span class="shop-help">Источник</span><p>WhatsApp · заявка с сайта</p></div><?php else:?><div><span class="shop-help">Покупатель</span><p><?=oh($r['email'])?><br><?=oh($r['phone'])?></p></div><?php endif;?><div><span class="shop-help">Автомобиль</span><p><?=oh($r['vehicle']?:'Не указан')?></p></div></div><div class="order-lines"><?php foreach($r['lines'] as $line):?><div><span><?=oh($line['name'])?> × <?=oh($line['qty'])?></span><strong><?=oh(om($line['subtotal']))?></strong></div><?php endforeach;?></div>
<?php if(($r['source']??'')==='whatsapp'&&$r['status']==='new'):?><p class="note">Заявка создана при переходе в WhatsApp. Отправка сообщения покупателем ещё не подтверждена.</p><?php endif;?>
<form class="shop-admin-form" method="post" action="/root?page=orders"><input type="hidden" name="csrf" value="<?=oh($csrf)?>"><input type="hidden" name="id" value="<?=oh($r['id'])?>"><div class="shop-fields"><label>Статус<select name="status"><?php foreach(ORDER_STATUS as $k=>$label):?><option value="<?=oh($k)?>" <?=$k===$r['status']?'selected':''?>><?=oh($label)?></option><?php endforeach;?></select></label></div><button class="shop-primary" type="submit">Сохранить статус</button></form></div></details><?php endforeach;?>
<?php if($pages>1):?><nav class="order-filters"><?php if($p>1):?><a class="shop-secondary" href="/root?page=orders&amp;status=<?=oh($filter)?>&amp;p=<?=$p-1?>">Назад</a><?php endif;?><span><?=$p?> / <?=$pages?></span><?php if($p<$pages):?><a class="shop-secondary" href="/root?page=orders&amp;status=<?=oh($filter)?>&amp;p=<?=$p+1?>">Далее</a><?php endif;?></nav><?php endif;?></div>